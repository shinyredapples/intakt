<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\FillBuildSlot;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Build\Contract\BuildServices;
use Intakt\Core\Lanes\Domain\LaneTask;
use Intakt\Core\Lanes\Domain\LaneTaskTransition;
use Intakt\Core\Lanes\Infrastructure\BuildSlots;
use Intakt\Core\Lanes\Infrastructure\LaneTasks;
use Intakt\Core\Platform\Contract\AsCommandHandler;
use Intakt\Plugin\WorkSource\Contract\Task;
use Intakt\Plugin\WorkSource\Contract\WorkerState;
use Intakt\Plugin\WorkSource\Contract\WorkSource;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Workflow\WorkflowInterface;

#[AsCommandHandler(handles: FillBuildSlot::class)]
final readonly class FillBuildSlotHandler
{
    public function __construct(
        private WorkSource $workSource,
        private BuildSlots $slots,
        private LaneTasks $tasks,
        private EntityManagerInterface $manager,
        #[Autowire(service: 'state_machine.lane_task')]
        private WorkflowInterface $laneTask,
        #[Autowire(param: BuildServices::SLOTS)]
        private int $slotCount,
    ) {
    }

    // Each pick comes from nextWork(), so the work source's checks before a pick (write access, a changed item, a failure) hold for every task a slot takes.
    public function __invoke(FillBuildSlot $command): void
    {
        if ($command->slot < 1 || $command->slot > $this->slotCount) {
            return;
        }

        $this->slots->open($command->slot);
        $passedOver = $this->tasks->notWaiting($command->project);

        while ($this->slots->isFree($command->slot)) {
            $task = $this->workSource->nextWork($command->project, WorkerState::Free, $passedOver)->task;

            // A source that offers a passed-over task again would loop for ever, so the slot stays free instead.
            if (!$task instanceof Task || in_array($task->number, $passedOver, true)) {
                return;
            }

            if ($this->claimed($command, $task)) {
                return;
            }

            $passedOver[] = $task->number;
        }
    }

    // A unique index refusing the task or its branch means another slot holds it, so the claim is lost and the slot moves on; outside the transaction, because PostgreSQL aborts a transaction on the refusal.
    private function claimed(FillBuildSlot $command, Task $task): bool
    {
        $this->tasks->record($command->project, $task->number);

        try {
            return $this->manager->getConnection()->transactional(fn (): bool => $this->startUnderLock($command, $task));
        } catch (UniqueConstraintViolationException) {
            return false;
        }
    }

    private function startUnderLock(FillBuildSlot $command, Task $task): bool
    {
        $laneTask = $this->tasks->locked($command->project, $task->number);

        if (!$laneTask instanceof LaneTask
            || !$this->laneTask->can($laneTask, LaneTaskTransition::Start->value)
            || !$this->slots->claim($command->slot, $laneTask->id(), $command->project, self::branchOf($task))) {
            return false;
        }

        $this->laneTask->apply($laneTask, LaneTaskTransition::Start->value);
        $this->manager->flush();

        return true;
    }

    // Two tasks that rework one pull request share its branch, so the pull request names the branch when there is one.
    private static function branchOf(Task $task): string
    {
        return null === $task->reworkOf ? 'issue/'.$task->number : 'pull-request/'.$task->reworkOf;
    }
}
