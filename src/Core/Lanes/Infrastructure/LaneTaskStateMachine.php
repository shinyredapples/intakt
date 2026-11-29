<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Infrastructure;

use Intakt\Core\Lanes\Domain\LaneTask;
use Intakt\Core\Lanes\Domain\LaneTaskState;
use Intakt\Core\Lanes\Domain\LaneTaskTransition;
use Symfony\Component\Workflow\Attribute\AsWorkflow;
use Symfony\Component\Workflow\Attribute\Transition;

// The name is spelled out because later parts of the build lane address the machine by it, so renaming this class must not rename the machine.
#[AsWorkflow(
    name: 'lane_task',
    supports: LaneTask::class,
    initialMarking: LaneTaskState::Waiting,
    markingStore: LaneTaskMarkingStore::class,
    places: LaneTaskState::class,
)]
final class LaneTaskStateMachine
{
    #[Transition(from: LaneTaskState::Waiting, to: LaneTaskState::Building)]
    public const string START = LaneTaskTransition::Start->value;

    #[Transition(from: LaneTaskState::Building, to: LaneTaskState::Parked)]
    public const string PARK = LaneTaskTransition::Park->value;

    #[Transition(from: LaneTaskState::Parked, to: LaneTaskState::Building)]
    public const string RESUME = LaneTaskTransition::Resume->value;

    #[Transition(from: LaneTaskState::Building, to: LaneTaskState::Pushed)]
    public const string PUSH = LaneTaskTransition::Push->value;

    #[Transition(from: LaneTaskState::Building, to: LaneTaskState::Failed)]
    public const string FAIL = LaneTaskTransition::Fail->value;

    // A rework goes back to waiting, not straight to building, because it must take a free slot like any other task.
    #[Transition(from: LaneTaskState::Pushed, to: LaneTaskState::Waiting)]
    public const string SEND_BACK = LaneTaskTransition::SendBack->value;
}
