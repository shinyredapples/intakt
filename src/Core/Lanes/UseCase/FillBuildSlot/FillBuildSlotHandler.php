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

// A slot builds one task at a time: it resumes the task its row holds, or takes the next one in the work source's order that no other slot holds, and after a build queues its own next fill.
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

    // Taken without waiting, so a second fill of a slot whose worker is alive ends at once; a killed worker's lock ends with its process, so the next fill resumes the slot from its row.
    public function __invoke(FillBuildSlot $fill): void
    {
        $lock = $this->locks->createLock(self::LOCK_PREFIX.$fill->slot, ttl: null);

        if (!$lock->acquire(blocking: false)) {
            return;
        }

        try {
            $this->fill($fill);
        } finally {
            $lock->release();
        }
    }

    // A task whose build could not start is passed over for the rest of this fill, so the slot takes the next task instead of idling.
    private function fill(FillBuildSlot $fill): void
    {
        $passedOver = [];

        while (($slot = $this->slotWithATask($fill, $passedOver)) instanceof BuildSlot) {
            $task = $slot->heldTask() ?? throw new LogicException(sprintf('Build slot %d is %s without a task.', $slot->number, $slot->place->value));
            $end = $this->build($slot, $task);

            if ($end->hasStarted()) {
                $this->slots->move($slot, SlotTransition::Finish);
                $this->commands->dispatch($fill);

                return;
            }

            $this->release($slot, $task, $end);
            $passedOver[] = $task->number;
        }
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
        $skipped = [...$passedOver, ...$this->slots->tasksHeldIn($lane->project)];

        while (($task = $this->work->nextWork($lane->project, WorkerState::Free, ...$skipped)->task) instanceof Task) {
            $skipped[] = $task->number;

            if ($this->isRework($slot, $lane, $task)) {
                continue;
            }

            if ($this->slots->take($slot, new SlotTask($lane, $task->number))) {
                return $slot;
            }

            // Refused by the branch's unique key, because another slot claimed the task after the held tasks were read.
            $slot = $this->slots->numbered($slot->number);
        }

        return null;
    }

    // Passed over, because a rework builds on its pull request's branch with the review's findings, which a fresh build of the task would not.
    private function isRework(BuildSlot $slot, LaneProject $lane, Task $task): bool
    {
        if (null === $task->reworkOf) {
            return false;
        }

        $this->logger->notice('Build slot {slot} passed over task #{task} of project {project}: it is a rework of pull request #{pull}, which the build lane does not build yet.', ['slot' => $slot->number, 'task' => $task->number, 'project' => $lane->project, 'pull' => $task->reworkOf]);

        return true;
    }

    private function build(BuildSlot $slot, SlotTask $task): TaskBuildEnd
    {
        if (SlotPlace::Taken === $slot->place) {
            $this->slots->move($slot, SlotTransition::Start);
        }

        return $this->builds->endOf($slot, $task);
    }

    private function release(BuildSlot $slot, SlotTask $task, TaskBuildEnd $end): void
    {
        $this->slots->move($slot, SlotTransition::Release);
        $this->logger->notice('Build slot {slot} passed over task #{task} of project {project}: its build could not start: {reason}', ['slot' => $slot->number, 'task' => $task->number, 'project' => $task->lane->project, 'reason' => $end->notStartedBecause]);
    }
}
