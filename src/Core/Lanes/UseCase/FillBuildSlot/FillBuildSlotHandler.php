<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\FillBuildSlot;

use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Build\Contract\BuildServices;
use Intakt\Core\Lanes\Domain\LaneTask;
use Intakt\Core\Lanes\Domain\LaneTaskTransition;
use Intakt\Core\Lanes\Infrastructure\BuildSlots;
use Intakt\Core\Lanes\Infrastructure\LaneTasks;
use Intakt\Core\Platform\Contract\AsCommandHandler;
use Intakt\Plugin\WorkSource\Contract\Task;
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

    public function __invoke(FillBuildSlot $command): void
    {
        if ($command->slot < 1 || $command->slot > $this->slotCount) {
            return;
        }

        // Read before the transaction opens, so a slow forge call never holds the database.
        $order = $this->workSource->queue($command->project)->ready();

        $this->manager->wrapInTransaction(fn () => $this->takeNextTask($command, $order));
    }

    /**
     * @param list<Task> $order
     */
    private function takeNextTask(FillBuildSlot $command, array $order): void
    {
        $this->slots->open($command->slot);

        if (!$this->slots->isFree($command->slot)) {
            return;
        }

        foreach ($order as $task) {
            $waiting = $this->tasks->waiting($command->project, $task->number);

            if ($waiting instanceof LaneTask && $this->slots->claim($command->slot, $waiting->id())) {
                $this->start($waiting);

                return;
            }
        }
    }

    private function start(LaneTask $task): void
    {
        $this->laneTask->apply($task, LaneTaskTransition::Start->value);
        $this->manager->flush();
    }
}
