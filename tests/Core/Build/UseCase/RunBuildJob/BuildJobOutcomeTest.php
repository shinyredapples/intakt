<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build\UseCase\RunBuildJob;

use Intakt\Core\Build\Contract\Rework;
use Intakt\Core\Build\Domain\BuildStopCause;
use Intakt\Core\Build\Domain\HoldReason;
use Intakt\Core\Build\UseCase\RunBuildJob\BuildJobOutcome;
use Intakt\Core\Build\UseCase\RunBuildJob\BuildVerdict;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(BuildJobOutcome::class)]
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
}
