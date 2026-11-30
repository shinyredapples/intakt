<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\FillBuildSlot;

use Doctrine\DBAL\Exception\RetryableException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Build\Contract\BuildServices;
use Intakt\Core\Lanes\Contract\LanesServices;
use Intakt\Core\Lanes\Domain\Branch;
use Intakt\Core\Lanes\Domain\Candidate;
use Intakt\Core\Lanes\Domain\LaneTask;
use Intakt\Core\Lanes\Domain\LaneTaskTransition;
use Intakt\Core\Lanes\Domain\ProjectAdmission;
use Intakt\Core\Lanes\Infrastructure\BuildSlots;
use Intakt\Core\Lanes\Infrastructure\BuildStarts;
use Intakt\Core\Lanes\Infrastructure\LaneTasks;
use Intakt\Core\Platform\Contract\AsCommandHandler;
use Intakt\Plugin\WorkSource\Contract\Task;
use Intakt\Plugin\WorkSource\Contract\WorkerState;
use Intakt\Plugin\WorkSource\Contract\WorkSource;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Workflow\WorkflowInterface;

#[AsCommandHandler(handles: FillBuildSlot::class)]
final readonly class FillBuildSlotHandler
{
    private const int CLAIMS_REFUSED_AT_MOST = 3;

    /**
     * @param array<string, int> $weeklyShares
     */
    public function __construct(
        private WorkSource $workSource,
        private BuildSlots $slots,
        private LaneTasks $tasks,
        private BuildStarts $starts,
        private EntityManagerInterface $manager,
        private LockFactory $locks,
        #[Autowire(service: 'state_machine.lane_task')]
        private WorkflowInterface $laneTask,
        #[Autowire(param: BuildServices::SLOTS)]
        private int $slotCount,
        #[Autowire(param: LanesServices::WEEKLY_SHARES)]
        private array $weeklyShares,
    ) {
    }

    // Each pick comes from nextWork(), so the work source's checks before a pick (write access, a changed item, a failure) hold for every task a slot takes.
    public function __invoke(FillBuildSlot $command): void
    {
        if ($command->slot < 1 || $command->slot > $this->slotCount) {
            return;
        }

        $this->slots->open($command->slot);
        $this->fillAgainWhenRefused($command->slot);
    }

    // A lock wait, a deadlock or a busy admission says another writer was in the way, not that anybody holds the task, so the task is not passed over: the slot starts again with a fresh read, a bounded number of times before Messenger retries the message.
    private function fillAgainWhenRefused(int $slot): void
    {
        for ($refusals = 1;; ++$refusals) {
            try {
                $this->fill($slot);

                return;
            } catch (RetryableException|AdmissionBusy $refused) {
                if (self::CLAIMS_REFUSED_AT_MOST === $refusals) {
                    throw $refused;
                }
            }
        }
    }

    // Each project is asked again only after its candidate was lost, because a pick may cost forge calls; the starts are read again before every claim, because a claim another slot won since may have moved another project ahead.
    private function fill(int $slot): void
    {
        // A busy slot asks no project for work, because a fill delivered again after its commit must cost no forge call.
        if (!$this->slots->isFree($slot)) {
            return;
        }

        $admission = new ProjectAdmission($this->weeklyShares);
        $projects = $admission->projectsThatBuild();
        // Each project's tasks in a place other than waiting are passed over from the start, so they cost no forge call.
        $passedOver = array_map($this->tasks->notWaiting(...), $projects);
        $candidates = array_map($this->candidateOf(...), $projects, $passedOver);

        while ($this->slots->isFree($slot)) {
            $startsSeen = $this->starts->thisWeek();
            $first = $admission->first(array_values(array_filter($candidates)), $startsSeen);
            if (!$first instanceof Candidate) {
                return;
            }

            try {
                if ($this->claimed($slot, $first, $startsSeen)) {
                    return;
                }
            } catch (AdmissionOrderOutdated) {
                continue;
            }

            $lost = (int) array_search($first->project, $projects, true);
            $passedOver[$lost][] = $first->task->number;
            $candidates[$lost] = $this->candidateOf($first->project, $passedOver[$lost]);
        }
    }

    // A source that offers a passed-over task again would loop for ever, so its project drops out of this fill instead.
    /**
     * @param list<int> $passedOver
     */
    private function candidateOf(string $project, array $passedOver): ?Candidate
    {
        $task = $this->workSource->nextWork($project, WorkerState::Free, $passedOver)->task;

        return $task instanceof Task && !in_array($task->number, $passedOver, true) ? new Candidate($project, $task) : null;
    }

    // A unique index refusing the task or its branch means another slot holds it, so the claim is lost and the slot moves on; caught outside the transaction, because PostgreSQL aborts a transaction on the refusal.
    /**
     * @param array<string, int> $startsSeen
     */
    private function claimed(int $slot, Candidate $candidate, array $startsSeen): bool
    {
        $this->tasks->record($candidate->project, $candidate->task->number);
        $admission = $this->locks->createLock(LanesServices::ADMISSION_LOCK);
        // Not waited for, because the lock is held only for one short transaction: a busy admission starts the fill again with a fresh read.
        if (!$admission->acquire()) {
            throw AdmissionBusy::byAnotherSlot();
        }

        try {
            return $this->slots->inOneTransaction(fn (): bool => $this->startHoldingTheSlot($slot, $candidate, $startsSeen));
        } catch (UniqueConstraintViolationException) {
            return false;
        } finally {
            $admission->release();
        }
    }

    // The slot is written before the task is read: SQLite has no row lock, so only its write lock, taken by the transaction's first statement, keeps another slot's commit from landing between the read of the task and the claim. The starts are read again under the admission lock, which every slot's claim takes until its commit, because the row locks of PostgreSQL and MySQL on two different slots let both claims pass the same count; a start another slot committed since the order was read sends this slot back to order the projects again. A task that cannot start answers false, which rolls the slot's claim back.
    /**
     * @param array<string, int> $startsSeen
     */
    private function startHoldingTheSlot(int $slot, Candidate $candidate, array $startsSeen): bool
    {
        $task = $candidate->task;
        if (!$this->slots->claim($slot, Branch::of($candidate->project, $task->number, $task->reworkBranch), $task->number)) {
            return false;
        }

        if ($this->starts->thisWeek() !== $startsSeen) {
            throw AdmissionOrderOutdated::byAnotherStart();
        }

        $laneTask = $this->tasks->locked($candidate->project, $task->number);

        if (!$laneTask instanceof LaneTask || !$this->laneTask->can($laneTask, LaneTaskTransition::Start->value)) {
            return false;
        }

        $this->laneTask->apply($laneTask, LaneTaskTransition::Start->value);
        $this->starts->record($candidate->project);
        $this->manager->flush();

        return true;
    }
}
