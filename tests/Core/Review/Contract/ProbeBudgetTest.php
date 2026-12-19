<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\Contract;

use Intakt\Core\Review\Contract\ProbeBudget;
use Intakt\Core\Review\Contract\ProbeOutcome;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ProbeBudget::class)]
#[UsesClass(ProbeOutcome::class)]
final class ProbeBudgetTest extends TestCase
{
    public function testAReviewStartsWithTenRunsAndFiveMinutesOfProbeTime(): void
    {
        self::assertEquals(new ProbeBudget(10, 300), ProbeBudget::forOneReview());
    }

    public function testASecondProbeGetsOnlyTheTimeTheFirstLeft(): void
    {
        $left = ProbeBudget::forOneReview()->after(ProbeOutcome::ran(0, '', 280.0));

        self::assertSame(20, $left->limitFor(240));
        self::assertSame(9, $left->runs);
    }

    public function testAProbeWithMoreBudgetLeftThanItsOwnLimitKeepsItsOwnLimit(): void
    {
        self::assertSame(240, ProbeBudget::forOneReview()->limitFor(240));
    }

    public function testPartSecondsAreChargedAsWholeSecondsSoShortRunsCannotOverspend(): void
    {
        self::assertSame(298, ProbeBudget::forOneReview()->after(ProbeOutcome::ran(0, '', 1.01))->seconds);
    }

    public function testATimedOutProbeIsChargedTheTimeItTook(): void
    {
        self::assertSame(0, new ProbeBudget(3, 60)->after(ProbeOutcome::timedOut('bin/probe passed its time limit of 60 seconds.', 60.2))->seconds);
    }

    public function testASpentBudgetNamesTheRunsAndSecondsItHasLeft(): void
    {
        self::assertSame('The review\'s probe budget is spent (0 runs and 42 seconds left).', new ProbeBudget(0, 42)->spent());
    }

    public function testABudgetNeverGoesBelowNothing(): void
    {
        $left = new ProbeBudget(0, 5)->after(ProbeOutcome::ran(0, '', 90.0));

        self::assertSame(0, $left->runs);
        self::assertSame(0, $left->seconds);
    }

    #[TestWith([1, 1, true])]
    #[TestWith([0, 300, false])]
    #[TestWith([10, 0, false])]
    public function testABudgetAllowsARunOnlyWithARunAndASecondLeft(int $runs, int $seconds, bool $allowed): void
    {
        self::assertSame($allowed, new ProbeBudget($runs, $seconds)->allowsARun());
    }

    #[TestWith([-1, 300])]
    #[TestWith([10, -1])]
    public function testANegativeBudgetIsRefused(int $runs, int $seconds): void
    {
        $this->expectException(InvalidArgumentException::class);

        new ProbeBudget($runs, $seconds);
    }
}
