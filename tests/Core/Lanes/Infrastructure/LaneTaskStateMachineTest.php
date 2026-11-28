<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\Infrastructure;

use Intakt\Core\Lanes\Domain\LaneTask;
use Intakt\Core\Lanes\Domain\LaneTaskState;
use Intakt\Core\Lanes\Domain\LaneTaskTransition;
use Intakt\Core\Lanes\Infrastructure\LaneTaskMarkingStore;
use Intakt\Core\Lanes\Infrastructure\LaneTaskStateMachine;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Workflow\Exception\NotEnabledTransitionException;
use Symfony\Component\Workflow\Registry;
use Symfony\Component\Workflow\Transition;
use Symfony\Component\Workflow\WorkflowInterface;

// The expected values are literal strings, so the attributes are compared with the machine the design names and not with themselves.
#[CoversClass(LaneTaskStateMachine::class)]
#[CoversClass(LaneTaskMarkingStore::class)]
#[UsesClass(LaneTask::class)]
#[UsesClass(LaneTaskState::class)]
#[UsesClass(LaneTaskTransition::class)]
final class LaneTaskStateMachineTest extends KernelTestCase
{
    public function testTheLaneMachineKeepsItsPlacesInTheirOrder(): void
    {
        self::assertSame(
            ['waiting' => 'waiting', 'building' => 'building', 'parked' => 'parked', 'pushed' => 'pushed', 'failed' => 'failed'],
            $this->laneMachine()->getDefinition()->getPlaces(),
        );
    }

    public function testTheLaneMachineKeepsItsTransitions(): void
    {
        $transitions = array_map(
            static fn (Transition $transition): array => [$transition->getName(), $transition->getFroms(), $transition->getTos()],
            $this->laneMachine()->getDefinition()->getTransitions(),
        );

        self::assertSame(
            [
                ['start', ['waiting'], ['building']],
                ['park', ['building'], ['parked']],
                ['resume', ['parked'], ['building']],
                ['push', ['building'], ['pushed']],
                ['fail', ['building'], ['failed']],
                ['send_back', ['pushed'], ['waiting']],
            ],
            $transitions,
        );
    }

    public function testATaskStartsWaiting(): void
    {
        self::assertSame(['waiting'], $this->laneMachine()->getDefinition()->getInitialPlaces());
        self::assertSame('waiting', $this->task()->place());
    }

    // The registrar names the service after the type, so only a state machine answers to this id.
    public function testTheLaneMachineIsAStateMachine(): void
    {
        self::assertTrue(self::getContainer()->has('state_machine.lane_task'));
    }

    public function testTheLaneMachineKeepsItsPlaceOnTheTask(): void
    {
        self::assertInstanceOf(LaneTaskMarkingStore::class, $this->laneMachine()->getMarkingStore());
    }

    public function testTheRegistryGivesTheLaneMachineForATask(): void
    {
        self::assertSame('lane_task', self::getContainer()->get(Registry::class)->get($this->task())->getName());
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function allowedTransitions(): iterable
    {
        yield 'a waiting task can start building' => ['waiting', 'start', 'building'];
        yield 'a building task can be parked' => ['building', 'park', 'parked'];
        yield 'a parked task can resume building' => ['parked', 'resume', 'building'];
        yield 'a building task can be pushed' => ['building', 'push', 'pushed'];
        yield 'a building task can fail' => ['building', 'fail', 'failed'];
        yield 'a pushed task sent back waits for a slot again' => ['pushed', 'send_back', 'waiting'];
    }

    #[DataProvider('allowedTransitions')]
    public function testAnAllowedTransitionMovesTheTask(string $from, string $transition, string $to): void
    {
        $task = $this->taskIn($from);

        self::assertTrue($this->laneMachine()->can($task, $transition));
        $this->laneMachine()->apply($task, $transition);

        self::assertSame($to, $task->place());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function refusedTransitions(): iterable
    {
        $allowed = ['start' => 'waiting', 'park' => 'building', 'resume' => 'parked', 'push' => 'building', 'fail' => 'building', 'send_back' => 'pushed'];

        foreach (['waiting', 'building', 'parked', 'pushed', 'failed'] as $place) {
            foreach ($allowed as $transition => $from) {
                if ($from !== $place) {
                    yield sprintf('a %s task cannot %s', $place, $transition) => [$place, $transition];
                }
            }
        }
    }

    #[DataProvider('refusedTransitions')]
    public function testARefusedTransitionLeavesTheTaskWhereItIs(string $place, string $transition): void
    {
        $task = $this->taskIn($place);

        self::assertFalse($this->laneMachine()->can($task, $transition));

        try {
            $this->laneMachine()->apply($task, $transition);
            self::fail('The transition was not refused.');
        } catch (NotEnabledTransitionException) {
            self::assertSame($place, $task->place());
        }
    }

    public function testAFailedTaskHasNoTransitionLeft(): void
    {
        self::assertSame([], $this->laneMachine()->getEnabledTransitions($this->taskIn('failed')));
    }

    public function testAPushedTaskCanOnlyBeSentBack(): void
    {
        self::assertSame(
            ['send_back'],
            array_map(
                static fn (Transition $transition): string => $transition->getName(),
                $this->laneMachine()->getEnabledTransitions($this->taskIn('pushed')),
            ),
        );
    }

    private function taskIn(string $place): LaneTask
    {
        $task = $this->task();
        $task->moveTo($place);

        return $task;
    }

    private function task(): LaneTask
    {
        return new LaneTask(Uuid::v7(), 'demo', 4166);
    }

    private function laneMachine(): WorkflowInterface
    {
        return self::getContainer()->get('state_machine.lane_task');
    }
}
