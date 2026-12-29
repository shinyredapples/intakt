<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build\Contract;

use Intakt\Core\Build\Contract\OutcomeCause;
use Intakt\Core\Build\Domain\BuildStopCause;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

#[CoversClass(OutcomeCause::class)]
final class OutcomeCauseTest extends TestCase
{
    #[TestWith([OutcomeCause::ReviewCycles, 'review_cycles'])]
    #[TestWith([OutcomeCause::ProtectedPaths, 'protected_paths'])]
    #[TestWith([OutcomeCause::ReviewBudget, 'review_budget'])]
    #[TestWith([OutcomeCause::SplitTier, 'split_tier'])]
    #[TestWith([OutcomeCause::BlockerMerge, 'blocker_merge'])]
    public function testTheReviewAndOwnerCausesKeepTheirStoredValue(OutcomeCause $cause, string $stored): void
    {
        self::assertSame($stored, $cause->value);
    }

    #[TestWith([BuildStopCause::NoProgress, OutcomeCause::NoProgress])]
    #[TestWith([BuildStopCause::RepeatedCommand, OutcomeCause::NoProgress])]
    #[TestWith([BuildStopCause::RepeatedError, OutcomeCause::NoProgress])]
    #[TestWith([BuildStopCause::AlternatingActions, OutcomeCause::NoProgress])]
    #[TestWith([BuildStopCause::RunawayCeiling, OutcomeCause::Ceiling])]
    #[TestWith([BuildStopCause::PerTaskTotal, OutcomeCause::Ceiling])]
    public function testAStopCauseMapsToTheCauseOfTheOutcomeItEnded(BuildStopCause $stop, OutcomeCause $expected): void
    {
        self::assertSame($expected, OutcomeCause::ofStop($stop));
    }
}
