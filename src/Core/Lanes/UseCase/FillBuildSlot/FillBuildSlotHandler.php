<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\FillBuildSlot;

use Intakt\Core\Build\Contract\TaskBuildEnd;
use Intakt\Core\Lanes\Domain\BuildSlot;
use Intakt\Core\Lanes\Domain\LaneProject;
use Intakt\Core\Lanes\Domain\SlotPlace;
use Intakt\Core\Lanes\Domain\SlotTask;
use Intakt\Core\Lanes\Domain\SlotTransition;
use Intakt\Core\Platform\Contract\AsCommandHandler;
use Intakt\Plugin\WorkSource\Contract\Task;
use Intakt\Plugin\WorkSource\Contract\WorkerState;
use Intakt\Plugin\WorkSource\Contract\WorkSource;
use LogicException;
use Psr\Log\LoggerInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Messenger\MessageBusInterface;

// A slot queues its own next fill after a build, because nothing else wakes a slot that just came free.
#[AsCommandHandler]
final readonly class FillBuildSlotHandler
{
    private const string LOCK_PREFIX = 'lanes-build-slot-';

    public function __construct(
        private BuildSlots $slots,
        private WorkSource $work,
        private SlotBuilds $builds,
        private MessageBusInterface $commands,
        private LockFactory $locks,
        private LoggerInterface $logger,
    ) {
    }

    // Taken without waiting, so a second fill of a slot whose worker is alive ends at once; a killed worker's lock ends with its process, so the next fill resumes the slot from its row. The next fill is queued only after the lock is released, because a worker that took it while the lock was held would end it at once and leave the slot idle.
    public function __invoke(FillBuildSlot $fill): void
    {
        $lock = $this->locks->createLock(self::LOCK_PREFIX.$fill->slot, ttl: null);

        if (!$lock->acquire(blocking: false)) {
            return;
        }

        try {
            $builtOne = $this->fill($fill);
        } finally {
            $lock->release();
        }

        if ($builtOne) {
            $this->commands->dispatch($fill);
        }
    }

    // A task whose build could not start is passed over for the rest of this fill, so the slot takes the next task instead of idling.
    private function fill(FillBuildSlot $fill): bool
    {
        $passedOver = [];

        while (($slot = $this->slotWithATask($fill, $passedOver)) instanceof BuildSlot) {
            $task = $slot->heldTask() ?? throw new LogicException(sprintf('Build slot %d is %s without a task.', $slot->number, $slot->place->value));
            $end = $this->build($slot, $task);

            if ($end->hasStarted()) {
                $this->finish($slot, $task, $end);

                return true;
            }

            $this->release($slot, $task, $end);
            $passedOver[] = $task->number;
        }

        return false;
    }

    // A slot that still holds a task resumes it, because only a killed worker leaves one there: the row names the task, never the message.
    /**
     * @param list<int> $passedOver
     */
    private function slotWithATask(FillBuildSlot $fill, array $passedOver): ?BuildSlot
    {
        $slot = $this->slots->numbered($fill->slot);

        return SlotPlace::Free === $slot->place ? $this->claimNext($slot, $fill->lane, $passedOver) : $slot;
    }

    /**
     * @param list<int> $passedOver
     */
    private function claimNext(BuildSlot $slot, LaneProject $lane, array $passedOver): ?BuildSlot
    {
        $skipped = [...$passedOver, ...$this->tasksOfTheLane($lane)];

        while (($task = $this->work->nextWork($lane->project, WorkerState::Free, ...$skipped)->task) instanceof Task) {
            $candidate = new SlotTask($lane, $task->number);

            if ($this->wasPassedOver($slot, $candidate, $skipped) || $this->isReworkOfAnothersPullRequest($slot, $lane, $task)) {
                return null;
            }

            $skipped[] = $task->number;

            // A rework that reaches this line is the lane's own, so it is passed over, never claimed.
            if (null === $task->reworkOf && $this->slots->take($slot, $candidate)) {
                return $slot;
            }

            // Refused because another slot claimed the task, or built it to its end, after the lane's tasks were read.
            $slot = $this->slots->numbered($slot->number);
        }

        return null;
    }

    // The held and the settled tasks together, because both are the lane's own: no slot takes one, and a pull request of one is no rework to stop at.
    /**
     * @return list<int>
     */
    private function tasksOfTheLane(LaneProject $lane): array
    {
        return [...$this->slots->tasksHeldIn($lane->project), ...$this->slots->settledIn($lane->project)];
    }

    // Ends the fill, because a task the slot asked to pass over is the work source breaking its contract, and building it would loop.
    /**
     * @param list<int> $skipped
     */
    private function wasPassedOver(BuildSlot $slot, SlotTask $candidate, array $skipped): bool
    {
        if (!in_array($candidate->number, $skipped, true)) {
            return false;
        }

        $this->logger->warning('Build slot {slot} stopped: the work source answered task #{task} of project {project}, which the slot asked it to pass over.', ['slot' => $slot->number, 'task' => $candidate->number, 'project' => $candidate->lane->project]);

        return true;
    }

    // Ends the fill instead of being passed over, because a rework builds on its pull request's branch with the review's findings, which a fresh build would not, and a later task must not take the place the order gives it. Not so for a pull request the lane's own build opened: it only waits for review, so the lane goes on past it. The lane's tasks are read again here, because the work source may have seen a pull request that a slot opened after this fill read them.
    private function isReworkOfAnothersPullRequest(BuildSlot $slot, LaneProject $lane, Task $task): bool
    {
        if (null === $task->reworkOf || in_array($task->number, $this->tasksOfTheLane($lane), true)) {
            return false;
        }

        $this->logger->notice('Build slot {slot} stopped: the next task of project {project} is #{task}, a rework of pull request #{pull}, which the build lane does not build yet, so it takes no later task in its place.', ['slot' => $slot->number, 'task' => $task->number, 'project' => $lane->project, 'pull' => $task->reworkOf]);

        return true;
    }

    private function build(BuildSlot $slot, SlotTask $task): TaskBuildEnd
    {
        if (SlotPlace::Taken === $slot->place) {
            $this->slots->move($slot, SlotTransition::Start);
        }

        return $this->builds->endOf($slot, $task);
    }

    // A started build that ended without a push is passed over by every later fill of the project, because the work source would offer it first again and the slot would spend the budget rebuilding it; a pushed one is passed over too, because its open pull request puts it first in the order as a rework.
    private function finish(BuildSlot $slot, SlotTask $task, TaskBuildEnd $end): void
    {
        $this->slots->finish($slot, $task, $end);

        if (!$end->wasPushed()) {
            $this->logger->notice('Build slot {slot} ended task #{task} of project {project} without a push, so the build lane passes it over until the next intakt:lanes:fill: {reason}', ['slot' => $slot->number, 'task' => $task->number, 'project' => $task->lane->project, 'reason' => $end->unpushedBecause]);
        }
    }

    private function release(BuildSlot $slot, SlotTask $task, TaskBuildEnd $end): void
    {
        $this->slots->move($slot, SlotTransition::Release);
        $this->logger->notice('Build slot {slot} passed over task #{task} of project {project}: its build could not start: {reason}', ['slot' => $slot->number, 'task' => $task->number, 'project' => $task->lane->project, 'reason' => $end->notStartedBecause]);
    }
}
