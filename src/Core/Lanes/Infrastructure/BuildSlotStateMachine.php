<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Infrastructure;

use Intakt\Core\Lanes\Contract\LanesServices;
use Intakt\Core\Lanes\Domain\BuildSlot;
use Intakt\Core\Lanes\Domain\SlotPlace;
use Intakt\Core\Lanes\Domain\SlotTransition;
use Symfony\Component\Workflow\Attribute\AsWorkflow;
use Symfony\Component\Workflow\Attribute\Transition;

// The machine of the task a build slot holds; the place is a column of the slot's row, so a worker started after a killed one finds it where it stopped.
#[AsWorkflow(
    name: LanesServices::BUILD_SLOT_MACHINE,
    supports: BuildSlot::class,
    initialMarking: SlotPlace::Free,
    markingProperty: 'place',
    places: SlotPlace::class,
)]
final class BuildSlotStateMachine
{
    #[Transition(from: SlotPlace::Free, to: SlotPlace::Taken)]
    public const string TAKE = SlotTransition::Take->value;

    #[Transition(from: SlotPlace::Taken, to: SlotPlace::Building)]
    public const string START = SlotTransition::Start->value;

    #[Transition(from: SlotPlace::Building, to: SlotPlace::Free)]
    public const string FINISH = SlotTransition::Finish->value;

    // From building, because only the build itself can tell that it could not start, and the slot hands the task over before it asks.
    #[Transition(from: SlotPlace::Building, to: SlotPlace::Free)]
    public const string RELEASE = SlotTransition::Release->value;
}
