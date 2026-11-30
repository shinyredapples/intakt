<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\FillBuildSlot;

use Doctrine\DBAL\Exception\RetryableException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Build\Contract\BuildServices;
use Intakt\Core\Lanes\Contract\LanesServices;
use Intakt\Core\Lanes\Domain\Branch;
use Intakt\Core\Lanes\Domain\LaneTask;
use Intakt\Core\Lanes\Domain\LaneTaskTransition;
use Intakt\Core\Lanes\Domain\ShareStanding;
use Intakt\Core\Lanes\Infrastructure\BuildSlots;
use Intakt\Core\Lanes\Infrastructure\BuildStarts;
use Intakt\Core\Lanes\Infrastructure\LaneTasks;
use Intakt\Core\Platform\Contract\AsCommandHandler;
use Intakt\Plugin\WorkSource\Contract\PassedOverTasks;
use Intakt\Plugin\WorkSource\Contract\Task;
use Intakt\Plugin\WorkSource\Contract\WorkerState;
use Intakt\Plugin\WorkSource\Contract\WorkSource;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Workflow\WorkflowInterface;

#[AsCommandHandler(handles: FillBuildSlot::class)]
final readonly class FillBuildSlotHandler
{
    private const int CLAIMS_REFUSED_AT_MOST = 3;

    /**
     * @param array<array-key, int> $weeklyShares
     */
    public function __construct(
        private WorkSource $workSource,
        private BuildSlots $slots,
        private LaneTasks $tasks,
        private BuildStarts $starts,
        private ClockInterface $clock,
        private EntityManagerInterface $manager,
        #[Autowire(service: 'state_machine.lane_task')]
        private WorkflowInterface $laneTask,
        #[Autowire(param: BuildServices::SLOTS)]
        private int $slotCount,
        #[Autowire(param: LanesServices::WEEKLY_SHARES)]
        private array $weeklyShares,
    ) {
    }

    // Each pick comes from nextWork(), so the work source's checks before a pick (write access, a changed item, a failure) and its order inside a project hold for every task a slot takes; the weekly shares only decide which project's pick it takes.
    public function __invoke(FillBuildSlot $command): void
    {
        if ($command->slot < 1 || $command->slot > $this->slotCount) {
            return;
        }

        $this->slots->open($command->slot);
        $this->fillAgainWhenRefused($command->slot);
    }

    // A lock wait or a deadlock says another writer was in the way, not that anybody holds the task, so the task is not passed over: the slot starts again with a fresh read and gets the same pick, a bounded number of times before Messenger retries the message.
    private function fillAgainWhenRefused(int $slot): void
    {
        for ($refusals = 1;; ++$refusals) {
            try {
                $this->fill($slot);

                return;
            } catch (RetryableException $refused) {
                if (self::CLAIMS_REFUSED_AT_MOST === $refusals) {
                    throw $refused;
                }
            }
        }
    }

    private function fill(int $slot): void
    {
        $passedOver = $this->passedOverByProject();

        while ($this->slots->isFree($slot)) {
            $admission = $this->nextAdmission($passedOver);
            if (!$admission instanceof Admission) {
                return;
            }

            $claim = $this->claimed($slot, $admission);
            if (Claim::Taken === $claim) {
                return;
            }

            if (Claim::Lost === $claim) {
                $passedOver[$admission->project] = $passedOver[$admission->project]->with($admission->task->number);
            }
        }
    }

    // Seeded with the tasks in a place other than waiting, because each would otherwise cost a forge call before it is refused.
    /**
     * @return array<array-key, PassedOverTasks>
     */
    private function passedOverByProject(): array
    {
        $passedOver = [];
        foreach (array_keys($this->weeklyShares) as $project) {
            $passedOver[$project] = new PassedOverTasks(...$this->tasks->notWaiting((string) $project));
        }

        return $passedOver;
    }

    // A project with nothing to build leaves its share to the next one; so does a source that offers a passed-over task again, which would loop for ever. The clock is read once here, for the pick, the claim's check and the recorded start.
    /**
     * @param array<array-key, PassedOverTasks> $passedOver
     */
    private function nextAdmission(array $passedOver): ?Admission
    {
        $now = $this->clock->now();
        $standing = new ShareStanding($this->weeklyShares, $this->starts->thisWeek($now));

        foreach ($standing->order() as $project) {
            $task = $this->workSource->nextWork($project, WorkerState::Free, $passedOver[$project])->task;
            if ($task instanceof Task && !$passedOver[$project]->contains($task->number)) {
                return new Admission($project, $task, $standing->from($project), $now);
            }
        }

        return null;
    }

    // A unique index refusing the task or its branch means another slot holds it, so the claim is lost and the slot moves on; caught outside the transaction, because PostgreSQL aborts a transaction on the refusal.
    private function claimed(int $slot, Admission $admission): Claim
    {
        $this->tasks->record($admission->project, $admission->task->number);

        try {
            return $this->slots->inOneTransaction(fn (): bool => $this->startHoldingTheSlot($slot, $admission)) ? Claim::Taken : Claim::Lost;
        } catch (UniqueConstraintViolationException) {
            return Claim::Lost;
        } catch (ProjectMustStillBeFurthestBehindItsShare) {
            return Claim::Outranked;
        }
    }

    // The slot is written before the task is read: SQLite has no row lock, so only its write lock, taken by the transaction's first statement, keeps another slot's commit from landing between the read of the task and the claim. A server takes the admission lock first instead, so the standing read after it sees every start committed before. A task that cannot start answers false, which rolls the slot's claim back.
    private function startHoldingTheSlot(int $slot, Admission $admission): bool
    {
        $this->slots->lockAdmission();
        $task = $admission->task;
        if (!$this->slots->claim($slot, Branch::of($admission->project, $task->number, $task->reworkBranch), $task->number)) {
            return false;
        }

        $this->confirmStillFurthestBehind($admission);
        $laneTask = $this->tasks->locked($admission->project, $task->number);

        if (!$laneTask instanceof LaneTask || !$this->laneTask->can($laneTask, LaneTaskTransition::Start->value)) {
            return false;
        }

        $this->laneTask->apply($laneTask, LaneTaskTransition::Start->value);
        $this->manager->flush();
        $this->starts->record($admission->project, $admission->at);

        return true;
    }

    // The standing was read before the pick, outside any lock, so another slot may have started a build in a rival project since; read again under the lock, it decides.
    private function confirmStillFurthestBehind(Admission $admission): void
    {
        if (!$admission->rivals->withStarts($this->starts->thisWeek($admission->at))->putsFirst($admission->project)) {
            throw new ProjectMustStillBeFurthestBehindItsShare($admission->project);
        }
    }
}
