<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\Infrastructure;

use Intakt\Core\Lanes\Domain\BuildSlot;
use Intakt\Core\Lanes\Domain\SlotPlace;
use Intakt\Core\Lanes\Domain\SlotTransition;
use Intakt\Core\Lanes\Infrastructure\BuildSlotStateMachine;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\Workflow\MarkingStore\MethodMarkingStore;
use Symfony\Component\Workflow\Registry;
use Symfony\Component\Workflow\Transition;
use Symfony\Component\Workflow\WorkflowInterface;

// The expected values are literal strings, so the attributes are compared with the machine the design names and not with themselves.
#[CoversClass(BuildSlotStateMachine::class)]
#[UsesClass(BuildSlot::class)]
#[UsesClass(SlotPlace::class)]
#[UsesClass(SlotTransition::class)]
final class BuildSlotStateMachineTest extends KernelTestCase
{
    public function testTheBuildSlotMachineHasTheFreeTakenAndBuildingPlaces(): void
    {
        self::assertSame(['free' => 'free', 'taken' => 'taken', 'building' => 'building'], $this->machine()->getDefinition()->getPlaces());
    }

    public function testTheBuildSlotMachineAllowsOnlyTakeStartFinishAndReleaseFromBuilding(): void
    {
        $transitions = array_map(
            static fn (Transition $transition): array => [$transition->getName(), $transition->getFroms(), $transition->getTos()],
            $this->machine()->getDefinition()->getTransitions(),
        );

        self::assertSame([
            ['take', ['free'], ['taken']],
            ['start', ['taken'], ['building']],
            ['finish', ['building'], ['free']],
            ['release', ['building'], ['free']],
        ], $transitions);
    }

    public function testANewBuildSlotIsFree(): void
    {
        self::assertSame(['free'], $this->machine()->getDefinition()->getInitialPlaces());
        self::assertSame(['free' => 1], $this->machine()->getMarking(new BuildSlot(1))->getPlaces());
    }

    public function testAFreeSlotCannotStartOrFinishWithoutTakingATask(): void
    {
        $slot = new BuildSlot(1);

        self::assertSame([true, false, false, false], [
            $this->machine()->can($slot, 'take'),
            $this->machine()->can($slot, 'start'),
            $this->machine()->can($slot, 'finish'),
            $this->machine()->can($slot, 'release'),
        ]);
    }

    public function testTheMachineKeepsItsPlaceInTheSlotsPlaceProperty(): void
    {
        $slot = new BuildSlot(1);

        $this->machine()->apply($slot, 'take');

        self::assertSame(SlotPlace::Taken, $slot->place);
        self::assertInstanceOf(MethodMarkingStore::class, $this->machine()->getMarkingStore());
    }

    public function testTheRegistryGivesTheStateMachineForABuildSlot(): void
    {
        self::assertTrue(self::getContainer()->has('state_machine.build_slot'));
        self::assertSame('build_slot', self::getContainer()->get(Registry::class)->get(new BuildSlot(1))->getName());
    }

    private function machine(): WorkflowInterface
    {
        $machine = self::getContainer()->get('state_machine.build_slot');
        self::assertInstanceOf(WorkflowInterface::class, $machine);

        return $machine;
    }
}
