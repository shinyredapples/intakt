<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\ReleaseBuildSlot;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Lanes\Contract\BuildEnd;
use Intakt\Core\Lanes\Contract\LanesServices;
use Intakt\Core\Lanes\Contract\SlotClaim;
use Intakt\Core\Lanes\Domain\LaneTask;
use Intakt\Core\Lanes\Domain\LaneTaskTransition;
use Intakt\Core\Lanes\Domain\ProjectsWithAShare;
use Intakt\Core\Lanes\Infrastructure\BuildSlots;
use Intakt\Core\Lanes\Infrastructure\LaneTasks;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\FillBuildSlot;
use Intakt\Core\Platform\Contract\AsCommandHandler;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Workflow\WorkflowInterface;

#[AsCommandHandler(handles: ReleaseBuildSlot::class)]
final readonly class ReleaseBuildSlotHandler
{
    /**
     * @param array<int|string, int> $shares
     */
    public function __construct(
        private BuildSlots $slots,
        private LaneTasks $tasks,
        private EntityManagerInterface $manager,
        #[Autowire(service: 'state_machine.lane_task')]
        private WorkflowInterface $laneTask,
        private MessageBusInterface $commands,
        #[Autowire(param: LanesServices::WEEKLY_SHARES)]
        private array $shares,
    ) {
    }

    public function __invoke(ReleaseBuildSlot $command): void
    {
        $this->slots->inOneTransaction(fn (): bool => $this->moveTheTaskOnFreeingItsSlot($command) && $this->queueTheFill($command));
    }

    // The slot is written before the task is read, as in the claim, because SQLite has no row lock and only its write lock, taken by the first statement, keeps another slot's commit out between the read and the move.
    private function moveTheTaskOnFreeingItsSlot(ReleaseBuildSlot $command): bool
    {
        if (!$this->freeItsSlot($command)) {
            return false;
        }

        $laneTask = $this->tasks->locked($command->project, $command->task);
        $transition = $this->transitionAfter($command);

        if (!$laneTask instanceof LaneTask || !$this->laneTask->can($laneTask, $transition->value)) {
            return false;
        }

        $this->laneTask->apply($laneTask, $transition->value);
        if (LaneTaskTransition::Park === $transition) {
            $laneTask->recordWhyItWaits($command->reason);
        }

        $this->manager->flush();

        return $this->theMoveIsStored($laneTask);
    }

    // Read through ??, as the end below, because a message serialized before the claim time and the end existed comes back with them uninitialized, and a plain read would throw.
    private function freeItsSlot(ReleaseBuildSlot $command): bool
    {
        $claimedAt = $command->claimedAt ?? null;

        return $claimedAt instanceof DateTimeImmutable
            ? $this->slots->releaseClaim(new SlotClaim($command->project, $command->task, $command->slot, $claimedAt))
            : $this->slots->release($command->slot, $command->project, $command->task);
    }

    private function transitionAfter(ReleaseBuildSlot $command): LaneTaskTransition
    {
        return match ($command->end ?? BuildEnd::NotStarted) {
            BuildEnd::Pushed => LaneTaskTransition::Push,
            BuildEnd::Failed => LaneTaskTransition::Fail,
            BuildEnd::Asked, BuildEnd::NotStarted => LaneTaskTransition::Park,
        };
    }

    // Read back, because a flush that matched no row raises nothing, and committing then would leave the task building with no slot, where no fill ever picks it again.
    private function theMoveIsStored(LaneTask $moved): bool
    {
        return $moved->place() === $this->tasks->storedPlaceOf($moved->project(), $moved->task());
    }

    // Queued inside the release's transaction, because the Doctrine transport writes on the same connection, so a consumer killed at any point leaves either the task in its slot or the free slot with its fills queued, never a free slot no message fills. One fill per project with a share, because a release rolled back to reads each fill's project as the only one to ask.
    private function queueTheFill(ReleaseBuildSlot $command): bool
    {
        foreach (ProjectsWithAShare::of($this->shares) as $project) {
            $this->commands->dispatch(new FillBuildSlot($project, $command->slot));
        }

        return true;
    }
}
