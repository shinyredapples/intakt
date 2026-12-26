<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build\UseCase\RunBuildJob;

use Intakt\Core\Build\Contract\Rework;
use Intakt\Core\Build\Domain\BuildStopCause;
use Intakt\Core\Build\Domain\HoldReason;
use Intakt\Core\Build\UseCase\RunBuildJob\AccountLimit;
use Intakt\Core\Build\UseCase\RunBuildJob\BuildJobOutcome;
use Intakt\Core\Build\UseCase\RunBuildJob\BuildVerdict;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(BuildJobOutcome::class)]
#[UsesClass(AccountLimit::class)]
#[UsesClass(HoldReason::class)]
final class BuildJobOutcomeTest extends TestCase
{
    private const string TEXT = 'Needs outside change: a release of the tool';

    public function testAJobThatEndedOnItsOwnWithoutACommitHoldsOnTheMarker(): void
    {
        $outcome = new BuildJobOutcome(BuildVerdict::NoCommits, pullRequestText: self::TEXT);

        self::assertSame(HoldReason::OutsideChange, $outcome->holdIn(new Rework([], null, '')));
    }

    public function testAJobWithAStopCauseHoldsNothing(): void
    {
        $outcome = new BuildJobOutcome(
            BuildVerdict::NoCommits,
            pullRequestText: self::TEXT,
            stopCause: BuildStopCause::NoProgress,
        );

        self::assertNull($outcome->holdIn(new Rework([], null, '')));
    }

    public function testAJobThatBuiltHoldsNothing(): void
    {
        $outcome = new BuildJobOutcome(BuildVerdict::Built, pullRequestText: self::TEXT);

        self::assertNull($outcome->holdIn(new Rework([], null, '')));
    }

    #[TestWith([BuildVerdict::NoCommits])]
    #[TestWith([BuildVerdict::NoPullRequestText])]
    public function testAJobThatEndedUnfinishedAtALimitNamesTheLimitAsItsFailure(BuildVerdict $verdict): void
    {
        self::assertSame(BuildJobOutcome::AT_A_LIMIT, new BuildJobOutcome($verdict)->limitedBy(new AccountLimit(null, ''))->failure());
        self::assertSame($verdict->reason(), new BuildJobOutcome($verdict)->limitedBy(null)->failure());
    }

    #[TestWith([BuildVerdict::Built, null, null], 'a job that built')]
    #[TestWith([BuildVerdict::NoCommits, null, self::TEXT], 'a job that wrote its text')]
    #[TestWith([BuildVerdict::NoCommits, BuildStopCause::NoProgress, null], 'a job the orchestrator stopped')]
    #[TestWith([BuildVerdict::MemoryKilled, null, null], 'a killed job')]
    public function testAJobThatEndedForAnotherReasonDidNotStopAtTheLimit(BuildVerdict $verdict, ?BuildStopCause $cause, ?string $text): void
    {
        $outcome = new BuildJobOutcome(
            $verdict,
            pullRequestText: $text,
            stopCause: $cause,
        )->limitedBy(new AccountLimit(null, ''));

        self::assertFalse($outcome->stoppedAtALimit());
        self::assertSame($outcome->built() ? null : $verdict->reason(), $outcome->failure());
    }
}
