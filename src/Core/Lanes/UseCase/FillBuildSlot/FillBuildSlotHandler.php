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
     * @param array<int|string, int> $shares
     */
    public function __construct(
        private WorkSource $workSource,
        private BuildSlots $slots,
        private LaneTasks $tasks,
        private BuildStarts $starts,
        private EntityManagerInterface $manager,
        #[Autowire(service: 'state_machine.lane_task')]
        private WorkflowInterface $laneTask,
        #[Autowire(param: BuildServices::SLOTS)]
        private int $slotCount,
        #[Autowire(param: LanesServices::WEEKLY_SHARES)]
        private array $shares,
        private ClockInterface $clock,
    ) {
    }

    // Each pick comes from nextWork(), so the work source's checks before a pick (write access, a changed item, a failure) hold for every task a slot takes. The message's project does not choose the work: every project with a share is asked, in the order of the week's standing.
    public function __invoke(FillBuildSlot $command): void
    {
        if ($command->slot < 1 || $command->slot > $this->slotCount) {
            return;
        }

        $this->slots->open(BuildSlots::ADMISSION_SLOT);
        $this->slots->open($command->slot);
        $this->fillAgainWhenRefused($command);
    }

    // A lock wait or a deadlock says another writer was in the way, not that anybody holds the task, so the task is not passed over: the slot starts again with a fresh read and gets the same pick, a bounded number of times before Messenger retries the message.
    private function fillAgainWhenRefused(FillBuildSlot $command): void
    {
        for ($refusals = 1;; ++$refusals) {
            try {
                $this->fill($command);

                return;
            } catch (RetryableException $refused) {
                if (self::CLAIMS_REFUSED_AT_MOST === $refusals) {
                    throw $refused;
                }
            }
        }
    }

    // An outranked claim means another slot committed a start after this walk read the order, or the week turned and its standing started again from nothing. One walk per slot and one for the week turning cover the usual case; a slot that is freed and started again meanwhile can outrank the fill once more, so a fill still outranked after them gives the message back to Messenger instead of acknowledging it while eligible work waits.
    private function fill(FillBuildSlot $command): void
    {
        $contenders = $this->projectsWithAShare();
        $walksAtMost = $this->slotCount + 1;

        for ($walks = 0; [] !== $contenders; ++$walks) {
            if ($walksAtMost === $walks) {
                throw SlotStillOutranked::of($command->slot, $walks);
            }

            $contenders = $this->contendersLeftAfterAWalk($command->slot, $contenders);
        }
    }

    // Shares are keyed by name, and PHP turns a name made of digits into an integer key, so the names are made text again.
    /**
     * @return list<string>
     */
    private function projectsWithAShare(): array
    {
        $shared = array_filter($this->shares, static fn (int $share): bool => $share > 0);

        return array_map(strval(...), array_keys($shared));
    }

    // An outranked claim keeps the projects not found empty, because they still have work and the next walk orders them again by the starts committed since.
    /**
     * @param list<string> $contenders
     *
     * @return list<string>
     */
    private function contendersLeftAfterAWalk(int $slot, array $contenders): array
    {
        $order = ShareStanding::of($this->shares, $this->starts->thisWeek($this->clock->now()), $contenders)->order();

        foreach ($order as $project) {
            $claim = $this->fillFromTheProject(new FillBuildSlot($project, $slot), $contenders);
            if (Claim::Lost !== $claim) {
                return Claim::Taken === $claim ? [] : $contenders;
            }

            $contenders = array_values(array_diff($contenders, [$project]));
        }

        return [];
    }

    // A slot that another worker filled meanwhile counts as taken, so no other project is asked for it.
    /**
     * @param list<string> $contenders
     */
    private function fillFromTheProject(FillBuildSlot $fill, array $contenders): Claim
    {
        $passedOver = new PassedOverTasks(...$this->tasks->notWaiting($fill->project));

        while ($this->slots->isFree($fill->slot)) {
            $task = $this->workSource->nextWork($fill->project, WorkerState::Free, $passedOver)->task;

            // A source that offers a passed-over task again would loop for ever, so the project offers nothing instead.
            if (!$task instanceof Task || $passedOver->contains($task->number)) {
                return Claim::Lost;
            }

            $claim = $this->claimed($fill, $task, $contenders);
            if (Claim::Lost !== $claim) {
                return $claim;
            }

            $passedOver = $passedOver->with($task->number);
        }

        return Claim::Taken;
    }

    // A unique index refusing the task or its branch means another slot holds it, so the claim is lost and the slot moves on; caught outside the transaction, because PostgreSQL aborts a transaction on the refusal.
    /**
     * @param list<string> $contenders
     */
    private function claimed(FillBuildSlot $fill, Task $task, array $contenders): Claim
    {
        $this->tasks->record($fill->project, $task->number);
        $claim = Claim::Lost;

        try {
            $this->slots->inOneTransaction(function () use ($fill, $task, $contenders, &$claim): bool {
                $claim = $this->startHoldingTheSlot($fill, $task, $contenders);

                return Claim::Taken === $claim;
            });
        } catch (UniqueConstraintViolationException) {
            return Claim::Lost;
        }

        return $claim;
    }

    // The admission lock comes first, so a claim never holds a branch's unique index entry while it waits for the admission row: otherwise slot 1, whose own row is the admission row, could wait on that entry while its holder waits on slot 1, a deadlock. On SQLite the lock writes nothing, so the claim is still the first statement and takes the write lock that keeps another slot's commit from landing between the read of the task and the claim. Both come before any plain read, so the standing is read after the claim before it committed. Anything but Taken rolls the slot's claim back.
    /**
     * @param list<string> $contenders
     */
    private function startHoldingTheSlot(FillBuildSlot $fill, Task $task, array $contenders): Claim
    {
        $this->slots->lockAdmission();
        if (!$this->slots->claim($fill->slot, Branch::of($fill->project, $task->number, $task->reworkBranch), $task->number)) {
            return Claim::Lost;
        }

        $laneTask = $this->tasks->locked($fill->project, $task->number);

        if (!$laneTask instanceof LaneTask || !$this->laneTask->can($laneTask, LaneTaskTransition::Start->value)) {
            return Claim::Lost;
        }

        if (!$this->confirmStillFurthestBehind($fill->project, $contenders)) {
            return Claim::Outranked;
        }

        $this->laneTask->apply($laneTask, LaneTaskTransition::Start->value);
        $this->manager->flush();

        return Claim::Taken;
    }

    // The clock is read once, so the start is charged to the week whose standing admitted it, also when the clock crosses into the next week between the check and the record.
    /**
     * @param list<string> $contenders
     */
    private function confirmStillFurthestBehind(string $project, array $contenders): bool
    {
        $at = $this->clock->now();

        if (0 !== ShareStanding::of($this->shares, $this->starts->thisWeek($at), $contenders)->positionOf($project)) {
            return false;
        }

        $this->starts->record($project, $at);

        return true;
    }
}
