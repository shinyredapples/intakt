<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\FillBuildSlot;

use Doctrine\DBAL\Exception\RetryableException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Build\Contract\BuildServices;
use Intakt\Core\Lanes\Domain\Branch;
use Intakt\Core\Lanes\Domain\LaneTask;
use Intakt\Core\Lanes\Domain\LaneTaskTransition;
use Intakt\Core\Lanes\Infrastructure\BuildSlots;
use Intakt\Core\Lanes\Infrastructure\LaneTasks;
use Intakt\Core\Platform\Contract\AsCommandHandler;
use Intakt\Plugin\WorkSource\Contract\PassedOverTasks;
use Intakt\Plugin\WorkSource\Contract\Task;
use Intakt\Plugin\WorkSource\Contract\WorkerState;
use Intakt\Plugin\WorkSource\Contract\WorkSource;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Workflow\WorkflowInterface;

#[AsCommandHandler(handles: FillBuildSlot::class)]
final readonly class FillBuildSlotHandler
{
    private const int CLAIMS_REFUSED_AT_MOST = 3;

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

    private function fill(FillBuildSlot $command): void
    {
        $passedOver = new PassedOverTasks(...$this->tasks->notWaiting($command->project));

        while ($this->slots->isFree($command->slot)) {
            $task = $this->workSource->nextWork($command->project, WorkerState::Free, $passedOver)->task;

            // A source that offers a passed-over task again would loop for ever, so the slot stays free instead.
            if (!$task instanceof Task || $passedOver->contains($task->number) || $this->claimed($command, $task)) {
                return;
            }

            $passedOver = $passedOver->with($task->number);
        }
    }

    // A unique index refusing the task or its branch means another slot holds it, so the claim is lost and the slot moves on; caught outside the transaction, because PostgreSQL aborts a transaction on the refusal.
    private function claimed(FillBuildSlot $command, Task $task): bool
    {
        $this->tasks->record($command->project, $task->number);

        try {
            return $this->slots->inOneTransaction(fn (): bool => $this->startHoldingTheSlot($command, $task));
        } catch (UniqueConstraintViolationException) {
            return false;
        }
    }

    // The slot is written before the task is read: SQLite has no row lock, so only its write lock, taken by the transaction's first statement, keeps another slot's commit from landing between the read of the task and the claim. A task that cannot start answers false, which rolls the slot's claim back.
    private function startHoldingTheSlot(FillBuildSlot $command, Task $task): bool
    {
        if (!$this->slots->claim($command->slot, Branch::of($command->project, $task->number, $task->reworkBranch), $task->number)) {
            return false;
        }

        $laneTask = $this->tasks->locked($command->project, $task->number);

        if (!$laneTask instanceof LaneTask || !$this->laneTask->can($laneTask, LaneTaskTransition::Start->value)) {
            return false;
        }

        $this->laneTask->apply($laneTask, LaneTaskTransition::Start->value);
        $this->manager->flush();

        return true;
    }
}
