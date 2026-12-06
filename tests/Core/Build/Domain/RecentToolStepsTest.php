<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build\Domain;

use Intakt\Core\Build\Domain\BuildStopCause;
use Intakt\Core\Build\Domain\RecentToolSteps;
use Intakt\Core\Build\Domain\ToolStep;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(RecentToolSteps::class)]
#[CoversClass(ToolStep::class)]
#[UsesClass(BuildStopCause::class)]
final class RecentToolStepsTest extends TestCase
{
    public function testTheSameCommandWithTheSameResultFourTimesInARowIsARepeatedCommand(): void
    {
        self::assertSame(BuildStopCause::RepeatedCommand, $this->steps('aA', 'aA', 'aA', 'aA')->stuckPattern());
    }

    public function testTheSameCommandWithTheSameResultThreeTimesIsNoPattern(): void
    {
        self::assertNull($this->steps('bB', 'aA', 'aA', 'aA')->stuckPattern());
    }

    public function testTheSameCommandWithAnotherResultEachTimeIsNoPattern(): void
    {
        self::assertNull($this->steps('aA', 'aB', 'aC', 'aD', 'aE', 'aF')->stuckPattern());
    }

    public function testTheSameErrorOfTheSameCommandThreeTimesInARowIsARepeatedError(): void
    {
        self::assertSame(BuildStopCause::RepeatedError, $this->steps('bB', 'a!', 'a!', 'a!')->stuckPattern());
    }

    public function testTheSameErrorOfThreeDifferentCommandsInARowIsARepeatedError(): void
    {
        self::assertSame(BuildStopCause::RepeatedError, $this->steps('bB', 'a!', 'c!', 'd!')->stuckPattern());
    }

    public function testThreeDifferentErrorsInARowAreNoPattern(): void
    {
        $steps = new RecentToolSteps([new ToolStep('a', 'X', true), new ToolStep('a', 'Y', true), new ToolStep('a', 'Z', true)]);

        self::assertNull($steps->stuckPattern());
    }

    public function testTheSameResultOfThreeDifferentCommandsThatDidNotFailIsNoPattern(): void
    {
        self::assertNull($this->steps('bB', 'aA', 'cA', 'dA')->stuckPattern());
    }

    public function testTheSameErrorTwiceIsNoPattern(): void
    {
        self::assertNull($this->steps('bB', 'cC', 'a!', 'a!')->stuckPattern());
    }

    public function testAResultThatOnceFailedAndOnceDidNotIsNotTheSameStep(): void
    {
        self::assertNull($this->steps('aA', 'aA', 'a!', 'aA')->stuckPattern());
    }

    public function testTwoActionsAlternatingForSixStepsIsAnAlternatingPattern(): void
    {
        self::assertSame(BuildStopCause::AlternatingActions, $this->steps('aA', 'bB', 'aA', 'bB', 'aA', 'bB')->stuckPattern());
    }

    public function testSixRunsOfOneCommandWhoseOutputAlternatesIsNoPattern(): void
    {
        self::assertNull($this->steps('aA', 'aB', 'aA', 'aB', 'aA', 'aB')->stuckPattern());
    }

    public function testTwoDifferentCallsAlternatingWithTheSameResultIsAnAlternatingPattern(): void
    {
        self::assertSame(BuildStopCause::AlternatingActions, $this->steps('aA', 'bA', 'aA', 'bA', 'aA', 'bA')->stuckPattern());
    }

    public function testTwoActionsAlternatingForFiveStepsIsNoPattern(): void
    {
        self::assertNull($this->steps('cC', 'bB', 'aA', 'bB', 'aA', 'bB')->stuckPattern());
    }

    public function testThreeActionsInTurnIsNoPattern(): void
    {
        self::assertNull($this->steps('aA', 'bB', 'cC', 'aA', 'bB', 'cC')->stuckPattern());
    }

    public function testEachCallIsPairedWithTheResultRightAfterIt(): void
    {
        $steps = RecentToolSteps::paired([['call', 'a'], ['result', 'A'], ['call', 'b'], ['error', 'B']]);

        self::assertEquals([new ToolStep('a', 'A', false), new ToolStep('b', 'B', true)], $steps->steps);
    }

    public function testOnlyTheStepsAfterAResultWithoutItsCallCount(): void
    {
        $steps = RecentToolSteps::paired([['call', 'a'], ['result', 'A'], ['result', 'X'], ['call', 'b'], ['result', 'B']]);

        self::assertEquals([new ToolStep('b', 'B', false)], $steps->steps);
    }

    public function testOnlyTheStepsAfterTwoCallsInARowCount(): void
    {
        $steps = RecentToolSteps::paired([['call', 'a'], ['result', 'A'], ['call', 'x'], ['call', 'b'], ['result', 'B']]);

        self::assertEquals([new ToolStep('b', 'B', false)], $steps->steps);
    }

    public function testACallStillWaitingForItsResultLeavesNoSteps(): void
    {
        $entries = [];
        foreach (range(1, 4) as $ignored) {
            $entries = [...$entries, ['call', 'a'], ['result', 'A']];
        }

        self::assertSame([], RecentToolSteps::paired([...$entries, ['call', 'a']])->steps);
    }

    public function testOnlyTheLongestPatternsStepsAreKept(): void
    {
        $entries = [];
        foreach (range(1, 9) as $step) {
            $entries = [...$entries, ['call', (string) $step], ['result', 'A']];
        }

        self::assertCount(RecentToolSteps::LONGEST, RecentToolSteps::paired($entries)->steps);
    }

    // Two letters a step, its call and its result, because the patterns read best as such a row; ! stands for an error result.
    private function steps(string ...$steps): RecentToolSteps
    {
        return new RecentToolSteps(array_values(array_map(static fn (string $step): ToolStep => new ToolStep($step[0], $step[1], '!' === $step[1]), $steps)));
    }
}
