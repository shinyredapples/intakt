<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build\Domain;

use DateTimeImmutable;
use DateTimeZone;
use Intakt\Core\Build\Domain\BuildLimits;
use Intakt\Core\Build\Domain\BuildProgress;
use Intakt\Core\Build\Domain\BuildStopCause;
use Intakt\Core\Build\Domain\BuildStopRule;
use Intakt\Core\Build\Domain\BuildWatch;
use Intakt\Core\Build\Domain\RecentToolSteps;
use Intakt\Core\Build\Domain\TaskSoFar;
use Intakt\Core\Build\Domain\ToolStep;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;

#[CoversClass(BuildStopRule::class)]
#[CoversClass(BuildWatch::class)]
#[UsesClass(BuildLimits::class)]
#[UsesClass(BuildProgress::class)]
#[UsesClass(BuildStopCause::class)]
#[UsesClass(TaskSoFar::class)]
#[UsesClass(RecentToolSteps::class)]
#[UsesClass(ToolStep::class)]
final class BuildStopRuleTest extends TestCase
{
    private const int ALLOWANCE = 1_000;

    private const int IDLE_SECONDS = 600;

    private const int CEILING = 4_000;

    private const int TASK_TOTAL = 10_000;

    private const int TASK_TOTAL_SECONDS = 9_000;

    private const int LOOK_SECONDS = 30;

    private MockClock $clock;

    private BuildStopRule $rule;

    public function testABuildOverItsAllowanceThatKeepsMakingProgressContinues(): void
    {
        $watch = $this->rule->startWatching($this->limits(), $this->progress(
            tokens: 900,
            content: 'a',
        ), $this->nothingEarlier());

        $this->clock->sleep(500);
        $watch = $this->rule->observe($watch, $this->progress(
            tokens: 1_500,
            content: 'b',
        ));
        $this->clock->sleep(500);
        $watch = $this->rule->observe($watch, $this->progress(
            tokens: 2_000,
            content: 'c',
        ));
        $this->clock->sleep(500);

        self::assertNull($this->rule->stopCause($watch));
    }

    public function testABuildPastItsTokenAllowanceThatKeepsMakingProgressUnderEveryLimitIsNotStopped(): void
    {
        $watch = $this->rule->startWatching($this->limits(), $this->progress(
            tokens: 1_200,
            content: 'a',
        ), new TaskSoFar(5_999, 5_000));

        foreach (range(1, 5) as $commit) {
            $this->clock->sleep(500);
            $watch = $this->rule->observe($watch, $this->progress(
                tokens: 1_200 + $commit * 500,
                content: (string) $commit,
            ));
        }
        $this->clock->sleep(BuildLimits::SESSION_SECONDS - 1 - 500 * 5);

        self::assertNull($this->rule->stopCause($watch));
    }

    public function testABuildUnderItsAllowanceIsNeverStoppedForLackOfProgress(): void
    {
        $watch = $this->rule->startWatching($this->limits(), $this->progress(
            tokens: 100,
            content: 'a',
        ), $this->nothingEarlier());

        $this->clock->sleep(self::IDLE_SECONDS * 4);
        $watch = $this->rule->observe($watch, $this->progress(
            tokens: 900,
            content: 'a',
        ));

        self::assertNull($this->rule->stopCause($watch));
    }

    public function testAContentChangingCommitResetsTheIdleTime(): void
    {
        $watch = $this->rule->startWatching($this->limits(), $this->progress(
            tokens: 1_200,
            content: 'a',
        ), $this->nothingEarlier());

        $this->clock->sleep(self::IDLE_SECONDS - 1);
        $watch = $this->rule->observe($watch, $this->progress(
            tokens: 1_300,
            content: 'b',
        ));
        $this->clock->sleep(self::IDLE_SECONDS - 1);

        self::assertNull($this->rule->stopCause($watch));
    }

    public function testAChangeInTheSetOfFailingTestsResetsTheIdleTime(): void
    {
        $watch = $this->rule->startWatching($this->limits(), $this->failing(1_200, ['testA' => 'failed', 'testB' => 'failed']), $this->nothingEarlier());

        $this->clock->sleep(self::IDLE_SECONDS - 1);
        $watch = $this->rule->observe($watch, $this->failing(1_300, ['testB' => 'failed']));
        $this->clock->sleep(self::IDLE_SECONDS - 1);

        self::assertNull($this->rule->stopCause($watch));
    }

    public function testAnEmptyCommitDoesNotResetTheIdleTime(): void
    {
        $watch = $this->rule->startWatching($this->limits(), $this->progress(
            tokens: 1_200,
            content: 'a',
        ), $this->nothingEarlier());

        $this->clock->sleep(self::IDLE_SECONDS - 1);
        $watch = $this->rule->observe($watch, $this->progress(
            tokens: 1_300,
            content: 'a',
        ));
        $this->clock->sleep(1);

        self::assertSame(BuildStopCause::NoProgress, $this->rule->stopCause($watch));
    }

    public function testARewordedFailureOfTheSameTestDoesNotResetTheIdleTime(): void
    {
        $watch = $this->rule->startWatching($this->limits(), $this->failing(1_200, ['testA' => 'expected 1, got 2', 'testB' => 'timed out']), $this->nothingEarlier());

        $this->clock->sleep(self::IDLE_SECONDS - 1);
        $watch = $this->rule->observe($watch, $this->failing(1_300, ['testB' => 'timed out after 30 s', 'testA' => 'expected 1, got 3']));
        $this->clock->sleep(1);

        self::assertSame(BuildStopCause::NoProgress, $this->rule->stopCause($watch));
    }

    public function testABuildOverItsAllowanceWithNoProgressJustBeforeTheIdleLimitContinues(): void
    {
        $watch = $this->rule->startWatching($this->limits(), $this->progress(
            tokens: 1_200,
            content: 'a',
        ), $this->nothingEarlier());

        $this->clock->sleep(self::IDLE_SECONDS - 1);
        $watch = $this->rule->observe($watch, $this->progress(
            tokens: 1_300,
            content: 'a',
        ));

        self::assertNull($this->rule->stopCause($watch));
    }

    public function testABuildIsNotStoppedAFractionOfASecondBeforeTheIdleLimit(): void
    {
        $this->clock->sleep(0.9);
        $watch = $this->rule->startWatching($this->limits(), $this->progress(
            tokens: 1_200,
            content: 'a',
        ), $this->nothingEarlier());

        $this->clock->sleep(self::IDLE_SECONDS - 1);
        $this->clock->sleep(0.2);

        self::assertNull($this->rule->stopCause($watch));
    }

    public function testReorderingNumericLookingTestNamesIsNoProgress(): void
    {
        $watch = $this->rule->startWatching($this->limits(), $this->failing(1_200, ['01' => 'failed', '1e0' => 'failed']), $this->nothingEarlier());

        $this->clock->sleep(self::IDLE_SECONDS - 1);
        $watch = $this->rule->observe($watch, $this->failing(1_300, ['1e0' => 'failed', '01' => 'failed']));
        $this->clock->sleep(1);

        self::assertSame(BuildStopCause::NoProgress, $this->rule->stopCause($watch));
    }

    public function testABuildOverItsAllowanceWithNoProgressAtTheIdleLimitStopsWithNoProgress(): void
    {
        $watch = $this->rule->startWatching($this->limits(), $this->progress(
            tokens: 1_200,
            content: 'a',
        ), $this->nothingEarlier());

        $this->clock->sleep(self::IDLE_SECONDS);
        $watch = $this->rule->observe($watch, $this->progress(
            tokens: 1_300,
            content: 'a',
        ));

        self::assertSame(BuildStopCause::NoProgress, $this->rule->stopCause($watch));
    }

    public function testADecisionStraddlingBothTimeLimitsReadsTheClockOnceAndPrefersTheTaskTotal(): void
    {
        $clock = new class implements ClockInterface {
            public DateTimeImmutable $instant;

            public bool $advance = false;

            public function now(): DateTimeImmutable
            {
                $now = $this->instant;
                if ($this->advance) {
                    $this->instant = $now->modify('+1 microsecond');
                }

                return $now;
            }
        };
        $clock->instant = new DateTimeImmutable('2026-11-30T00:00:00.000000Z');
        $rule = new BuildStopRule($clock);
        $watch = $rule->startWatching(new BuildLimits(1, 600, 100, 1000, 9000), new BuildProgress(0, '', [], false), new TaskSoFar(6000, 0));
        $clock->instant = $clock->instant->modify('+2999 seconds +999999 microseconds');
        $clock->advance = true;

        self::assertNull($rule->stopCause($watch));
        self::assertSame(BuildStopCause::PerTaskTotal, $rule->stopCause($watch));
    }

    public function testOneElapsedSecondAtTheEndOfDaylightSavingTimeCountsAsOneSecond(): void
    {
        $zone = new DateTimeZone('America/New_York');
        $clock = new class implements ClockInterface {
            public DateTimeImmutable $instant;

            public function now(): DateTimeImmutable
            {
                return $this->instant;
            }
        };
        $clock->instant = new DateTimeImmutable('2026-11-01T05:59:59Z')->setTimezone($zone);
        $rule = new BuildStopRule($clock);
        $watch = $rule->startWatching(new BuildLimits(10, 1, 100, 200, BuildLimits::SESSION_SECONDS), new BuildProgress(10, 'same', [], false), $this->nothingEarlier());

        $clock->instant = new DateTimeImmutable('2026-11-01T06:00:00Z')->setTimezone($zone);

        self::assertSame(BuildStopCause::NoProgress, $rule->stopCause($watch));
    }

    public function testABuildThatCrossesItsAllowanceLongAfterItsLastProgressStopsWithNoProgress(): void
    {
        $watch = $this->rule->startWatching($this->limits(), $this->progress(
            tokens: 100,
            content: 'a',
        ), $this->nothingEarlier());

        $this->clock->sleep(self::IDLE_SECONDS);
        $watch = $this->rule->observe($watch, $this->progress(
            tokens: self::ALLOWANCE,
            content: 'a',
        ));

        self::assertSame(BuildStopCause::NoProgress, $this->rule->stopCause($watch));
    }

    public function testABuildReachingTheRunawayCeilingStopsWhileStillMakingProgress(): void
    {
        $watch = $this->rule->startWatching($this->limits(), $this->progress(
            tokens: 3_000,
            content: 'a',
        ), $this->nothingEarlier());

        $this->clock->sleep(10);
        $watch = $this->rule->observe($watch, $this->progress(
            tokens: self::CEILING,
            content: 'b',
        ));

        self::assertSame(BuildStopCause::RunawayCeiling, $this->rule->stopCause($watch));
    }

    public function testABuildJustBelowTheRunawayCeilingThatMakesProgressContinues(): void
    {
        $watch = $this->rule->startWatching($this->limits(), $this->progress(
            tokens: 3_000,
            content: 'a',
        ), $this->nothingEarlier());

        $this->clock->sleep(10);
        $watch = $this->rule->observe($watch, $this->progress(
            tokens: self::CEILING - 1,
            content: 'b',
        ));

        self::assertNull($this->rule->stopCause($watch));
    }

    public function testABuildAtTheScriptsCutOnTheClockIsNotYetAtTheCeiling(): void
    {
        $watch = $this->rule->startWatching(new BuildLimits(5_000_000, 600, 20_000_000, 50_000_000, 9_000), $this->progress(
            tokens: 0,
            content: 'a',
        ), $this->nothingEarlier());

        $this->clock->sleep(BuildLimits::SESSION_SECONDS);
        $watch = $this->rule->observe($watch, $this->progress(
            tokens: 0,
            content: 'b',
        ));

        self::assertNull($this->rule->stopCause($watch));
    }

    public function testABuildReachingTheCeilingInSecondsOnTheClockStopsWhateverItsTokens(): void
    {
        $watch = $this->rule->startWatching($this->limits(), $this->progress(
            tokens: 0,
            content: 'a',
        ), $this->nothingEarlier());

        $this->clock->sleep(BuildLimits::SESSION_SECONDS + BuildLimits::CEILING_MARGIN_SECONDS - 1);
        $watch = $this->rule->observe($watch, $this->progress(
            tokens: 0,
            content: 'b',
        ));
        $justBefore = $this->rule->stopCause($watch);
        $this->clock->sleep(1);

        self::assertNull($justBefore);
        self::assertSame(BuildStopCause::RunawayCeiling, $this->rule->stopCause($watch));
    }

    public function testATaskReachingItsTotalOfTokensAcrossContinuationsStopsWhileStillMakingProgress(): void
    {
        $watch = $this->rule->startWatching($this->limits(), $this->progress(
            tokens: 100,
            content: 'a',
        ), new TaskSoFar(0, 9_400));

        $this->clock->sleep(10);
        $justBelow = $this->rule->stopCause($this->rule->observe($watch, $this->progress(
            tokens: 599,
            content: 'b',
        )));
        $watch = $this->rule->observe($watch, $this->progress(
            tokens: 600,
            content: 'b',
        ));

        self::assertNull($justBelow);
        self::assertSame(BuildStopCause::PerTaskTotal, $this->rule->stopCause($watch));
    }

    public function testATaskReachingItsTotalOfSecondsOnTheClockStopsWhateverItsTokens(): void
    {
        $watch = $this->rule->startWatching($this->limits(), $this->progress(
            tokens: 0,
            content: 'a',
        ), new TaskSoFar(self::TASK_TOTAL_SECONDS - 1_000, 0));

        $this->clock->sleep(999);
        $watch = $this->rule->observe($watch, $this->progress(
            tokens: 0,
            content: 'b',
        ));
        $justBefore = $this->rule->stopCause($watch);
        $this->clock->sleep(1);

        self::assertNull($justBefore);
        self::assertSame(BuildStopCause::PerTaskTotal, $this->rule->stopCause($watch));
    }

    public function testABuildStartedAtAMomentWithMicrosecondsStopsAtTheCeilingExactlyAtItsSeconds(): void
    {
        $clock = new MockClock('2038-01-19T02:24:08.000003Z');
        $rule = new BuildStopRule($clock);
        $watch = $rule->startWatching(new BuildLimits(10, 600, 100, 1000, 9000), new BuildProgress(0, '', [], false), $this->nothingEarlier());

        $clock->sleep(BuildLimits::SESSION_SECONDS + BuildLimits::CEILING_MARGIN_SECONDS);

        self::assertSame(BuildStopCause::RunawayCeiling, $rule->stopCause($watch));
    }

    public function testATaskStartedAtAMomentWithMicrosecondsStopsAtItsTotalOfSecondsExactlyAtTheLimit(): void
    {
        $clock = new MockClock('2038-01-19T02:24:08.000003Z');
        $rule = new BuildStopRule($clock);
        $watch = $rule->startWatching(new BuildLimits(10, 600, 100, 1000, 9000), new BuildProgress(0, '', [], false), new TaskSoFar(7_000, 0));

        $clock->sleep(1_999.999999);
        $justBefore = $rule->stopCause($watch);
        $clock->sleep(0.000001);

        self::assertNull($justBefore);
        self::assertSame(BuildStopCause::PerTaskTotal, $rule->stopCause($watch));
    }

    public function testAnEarlierTotalOfTokensNearTheLargestIntegerStopsWithThePerTaskTotal(): void
    {
        $watch = $this->rule->startWatching(new BuildLimits(1, 600, 1, PHP_INT_MAX, 9000), $this->progress(
            tokens: 0,
            content: 'a',
        ), new TaskSoFar(0, PHP_INT_MAX - 1));

        $justBefore = $this->rule->stopCause($watch);
        $watch = $this->rule->observe($watch, $this->progress(
            tokens: 1,
            content: 'b',
        ));

        self::assertNull($justBefore);
        self::assertSame(BuildStopCause::PerTaskTotal, $this->rule->stopCause($watch));
    }

    public function testARunningCheckKeepsTheBuildGoingPastTheIdleLimit(): void
    {
        $watch = $this->rule->startWatching($this->limits(), $this->progress(
            tokens: 1_200,
            content: 'a',
        ), $this->nothingEarlier());

        $this->clock->sleep(self::IDLE_SECONDS - 1);
        $watch = $this->rule->observe($watch, $this->checking(1_300));
        $this->clock->sleep(self::IDLE_SECONDS * 3);
        $watch = $this->rule->observe($watch, $this->checking(1_300));

        self::assertNull($this->rule->stopCause($watch));
    }

    public function testTheIdleTimeStartsAgainWhenARunningCheckEnds(): void
    {
        $watch = $this->rule->startWatching($this->limits(), $this->progress(
            tokens: 1_200,
            content: 'a',
        ), $this->nothingEarlier());

        $this->clock->sleep(self::IDLE_SECONDS + 1);
        $watch = $this->rule->observe($watch, $this->checking(1_300));
        $this->clock->sleep(self::IDLE_SECONDS + 1);
        $watch = $this->rule->observe($watch, $this->progress(
            tokens: 1_300,
            content: 'a',
        ));
        $this->clock->sleep(self::IDLE_SECONDS - 1);
        $watch = $this->rule->observe($watch, $this->progress(
            tokens: 1_300,
            content: 'a',
        ));
        $justBeforeTheLimit = $this->rule->stopCause($watch);
        $this->clock->sleep(1);
        $watch = $this->rule->observe($watch, $this->progress(
            tokens: 1_300,
            content: 'a',
        ));

        self::assertNull($justBeforeTheLimit);
        self::assertSame(BuildStopCause::NoProgress, $this->rule->stopCause($watch));
    }

    public function testARefusedOutputRightAfterARunningCheckDoesNotKeepThatCheckRunning(): void
    {
        $watch = $this->rule->startWatching($this->limits(), $this->progress(
            tokens: 1_200,
            content: 'a',
        ), $this->nothingEarlier());

        $this->clock->sleep(60);
        $watch = $this->rule->observe($watch, $this->checking(1_300));
        $this->clock->sleep(self::LOOK_SECONDS);
        $watch = $watch->seeingNothing();
        $this->clock->sleep(self::IDLE_SECONDS - self::LOOK_SECONDS);

        self::assertSame(BuildStopCause::NoProgress, $this->rule->stopCause($watch));
    }

    public function testObservingNothingIsNoProgressAndKeepsTheLastTokenCount(): void
    {
        $watch = $this->rule->startWatching($this->limits(), $this->progress(
            tokens: 1_200,
            content: 'a',
        ), $this->nothingEarlier());
        $this->clock->sleep(60);
        $watch = $this->rule->observe($watch, $this->checking(1_300));
        $checkSeenAt = $watch->lastProgressAt;

        $this->clock->sleep(self::LOOK_SECONDS);
        $watch = $this->rule->observeNothing($watch);

        self::assertSame([$checkSeenAt, 1_300, false], [$watch->lastProgressAt, $watch->latest->tokensUsed, $watch->latest->checkRunning]);
    }

    public function testOnlyRefusedLooksAfterARunningCheckStopTheBuildAtTheFirstLookAtTheIdleLimit(): void
    {
        $watch = $this->rule->startWatching($this->limits(), $this->progress(
            tokens: 1_200,
            content: 'a',
        ), $this->nothingEarlier());
        $this->clock->sleep(60);
        $watch = $this->rule->observe($watch, $this->checking(1_300));
        $checkSeenAt = $this->clock->now();

        do {
            $this->clock->sleep(self::LOOK_SECONDS);
            $watch = $watch->seeingNothing();
            $cause = $this->rule->stopCause($watch);
        } while (!$cause instanceof BuildStopCause);

        self::assertSame(BuildStopCause::NoProgress, $cause);
        self::assertEquals($checkSeenAt->modify(sprintf('+%d seconds', self::IDLE_SECONDS)), $this->clock->now());
    }

    public function testACheckSeenEndedAfterARefusedLookIsNoProgress(): void
    {
        $watch = $this->rule->startWatching($this->limits(), $this->progress(
            tokens: 1_200,
            content: 'a',
        ), $this->nothingEarlier());

        $this->clock->sleep(60);
        $watch = $this->rule->observe($watch, $this->checking(1_300));
        $this->clock->sleep(self::LOOK_SECONDS);
        $watch = $watch->seeingNothing();
        $this->clock->sleep(self::IDLE_SECONDS - self::LOOK_SECONDS);
        $watch = $this->rule->observe($watch, $this->progress(
            tokens: 1_300,
            content: 'a',
        ));

        self::assertSame(BuildStopCause::NoProgress, $this->rule->stopCause($watch));
    }

    public function testARefusedLookKeepsTheContentOfTheLastReadableLook(): void
    {
        $watch = $this->rule->startWatching($this->limits(), $this->progress(
            tokens: 1_200,
            content: 'a',
        ), $this->nothingEarlier());

        $this->clock->sleep(self::LOOK_SECONDS);
        $watch = $watch->seeingNothing();
        $this->clock->sleep(self::IDLE_SECONDS - self::LOOK_SECONDS);
        $watch = $this->rule->observe($watch, $this->progress(
            tokens: 1_300,
            content: 'a',
        ));

        self::assertSame(BuildStopCause::NoProgress, $this->rule->stopCause($watch));
    }

    public function testThePerTaskTotalWinsOverTheCeilingAndNoProgress(): void
    {
        $watch = $this->rule->startWatching($this->limits(), $this->progress(
            tokens: 1_200,
            content: 'a',
        ), new TaskSoFar(0, self::TASK_TOTAL - self::CEILING));

        $this->clock->sleep(self::IDLE_SECONDS);
        $watch = $this->rule->observe($watch, $this->progress(
            tokens: self::CEILING,
            content: 'a',
        ));

        self::assertSame(BuildStopCause::PerTaskTotal, $this->rule->stopCause($watch));
    }

    public function testThePerTaskTotalOnTheClockWinsOverTheCeilingOnTheClock(): void
    {
        $watch = $this->rule->startWatching($this->limits(), $this->progress(
            tokens: 0,
            content: 'a',
        ), new TaskSoFar(self::TASK_TOTAL_SECONDS - BuildLimits::SESSION_SECONDS, 0));

        $this->clock->sleep(BuildLimits::SESSION_SECONDS);

        self::assertSame(BuildStopCause::PerTaskTotal, $this->rule->stopCause($watch));
    }

    public function testTheCeilingWinsOverNoProgress(): void
    {
        $watch = $this->rule->startWatching($this->limits(), $this->progress(
            tokens: 1_200,
            content: 'a',
        ), $this->nothingEarlier());

        $this->clock->sleep(self::IDLE_SECONDS);
        $watch = $this->rule->observe($watch, $this->progress(
            tokens: self::CEILING,
            content: 'a',
        ));

        self::assertSame(BuildStopCause::RunawayCeiling, $this->rule->stopCause($watch));
    }

    public function testTheCeilingAndThePerTaskTotalStopABuildEvenWhileACheckRuns(): void
    {
        $watch = $this->rule->startWatching($this->limits(), $this->progress(
            tokens: 1_200,
            content: 'a',
        ), $this->nothingEarlier());
        $continuation = $this->rule->startWatching($this->limits(), $this->progress(
            tokens: 1_200,
            content: 'a',
        ), new TaskSoFar(0, self::TASK_TOTAL - 1_300));

        $this->clock->sleep(10);
        $ceiling = $this->rule->observe($watch, $this->checking(self::CEILING));
        $total = $this->rule->observe($continuation, $this->checking(1_300));
        $this->clock->sleep(BuildLimits::SESSION_SECONDS + BuildLimits::CEILING_MARGIN_SECONDS);
        $onTheClock = $this->rule->observe($watch, $this->checking(1_300));

        self::assertSame(BuildStopCause::RunawayCeiling, $this->rule->stopCause($ceiling));
        self::assertSame(BuildStopCause::PerTaskTotal, $this->rule->stopCause($total));
        self::assertSame(BuildStopCause::RunawayCeiling, $this->rule->stopCause($onTheClock));
    }

    public function testABuildOverItsAllowanceStuckInAPatternStopsBeforeItsIdleTimeIsOver(): void
    {
        $watch = $this->rule->startWatching($this->limits(), $this->progress(1_200), $this->nothingEarlier());

        $this->clock->sleep(self::LOOK_SECONDS);
        $watch = $this->rule->observe($watch, $this->stuck(1_300));

        self::assertSame(BuildStopCause::RepeatedCommand, $this->rule->stopCause($watch));
    }

    public function testABuildStuckInAPatternRightAfterAContentChangeStillStops(): void
    {
        $watch = $this->rule->startWatching($this->limits(), $this->progress(1_200), $this->nothingEarlier());

        $this->clock->sleep(self::LOOK_SECONDS);
        $watch = $this->rule->observe($watch, new BuildProgress(1_300, 'b', [], false, $this->repeatedSteps()));

        self::assertSame(BuildStopCause::RepeatedCommand, $this->rule->stopCause($watch));
    }

    public function testABuildWhoseCheckRunsIsNeverStoppedForAStuckPattern(): void
    {
        $watch = $this->rule->startWatching($this->limits(), $this->progress(1_200), $this->nothingEarlier());

        $this->clock->sleep(self::IDLE_SECONDS * 2);
        $watch = $this->rule->observe($watch, $this->stuckWhileChecking(1_300));

        self::assertNull($this->rule->stopCause($watch));
    }

    public function testABuildUnderItsAllowanceIsNeverStoppedForAStuckPattern(): void
    {
        $watch = $this->rule->startWatching($this->limits(), $this->progress(100), $this->nothingEarlier());

        $this->clock->sleep(self::LOOK_SECONDS);
        $watch = $this->rule->observe($watch, $this->stuck(900));

        self::assertNull($this->rule->stopCause($watch));
    }

    public function testThePerTaskTotalAndTheCeilingWinOverAStuckPattern(): void
    {
        $watch = $this->rule->startWatching($this->limits(), $this->progress(1_200), $this->nothingEarlier());
        $continuation = $this->rule->startWatching($this->limits(), $this->progress(1_200), new TaskSoFar(0, self::TASK_TOTAL - 1_300));

        $this->clock->sleep(self::LOOK_SECONDS);
        $ceiling = $this->rule->observe($watch, $this->stuck(self::CEILING));
        $total = $this->rule->observe($continuation, $this->stuck(1_300));

        self::assertSame([BuildStopCause::RunawayCeiling, BuildStopCause::PerTaskTotal], [$this->rule->stopCause($ceiling), $this->rule->stopCause($total)]);
    }

    public function testARefusedLookDuringARunningCheckDoesNotStopTheBuildForTheStepsOfTheLookBefore(): void
    {
        $watch = $this->rule->startWatching($this->limits(), $this->progress(1_200), $this->nothingEarlier());

        $this->clock->sleep(self::LOOK_SECONDS);
        $watch = $this->rule->observe($watch, $this->stuckWhileChecking(1_300));
        $this->clock->sleep(self::LOOK_SECONDS);

        self::assertNull($this->rule->stopCause($this->rule->observeNothing($watch)));
    }

    public function testAReadableLookAfterARefusedOneThatShowsAStuckPatternStopsTheBuild(): void
    {
        $watch = $this->rule->startWatching($this->limits(), $this->progress(1_200), $this->nothingEarlier());

        $this->clock->sleep(self::LOOK_SECONDS);
        $watch = $this->rule->observeNothing($this->rule->observe($watch, $this->stuckWhileChecking(1_300)));
        $this->clock->sleep(self::LOOK_SECONDS);

        self::assertSame(BuildStopCause::RepeatedCommand, $this->rule->stopCause($this->rule->observe($watch, $this->stuck(1_300))));
    }

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-11-25 10:00:00 UTC');
        $this->rule = new BuildStopRule($this->clock);
    }

    private function limits(): BuildLimits
    {
        return new BuildLimits(self::ALLOWANCE, self::IDLE_SECONDS, self::CEILING, self::TASK_TOTAL, self::TASK_TOTAL_SECONDS);
    }

    private function progress(int $tokens, string $content = 'a'): BuildProgress
    {
        return new BuildProgress($tokens, $content, [], false);
    }

    private function nothingEarlier(): TaskSoFar
    {
        return new TaskSoFar(0, 0);
    }

    /**
     * @param array<string, string> $failing
     */
    private function failing(int $tokens, array $failing): BuildProgress
    {
        return new BuildProgress($tokens, 'a', $failing, false);
    }

    private function checking(int $tokens): BuildProgress
    {
        return new BuildProgress($tokens, 'a', [], true);
    }

    private function stuck(int $tokens): BuildProgress
    {
        return new BuildProgress($tokens, 'a', [], false, $this->repeatedSteps());
    }

    private function stuckWhileChecking(int $tokens): BuildProgress
    {
        return new BuildProgress($tokens, 'a', [], true, $this->repeatedSteps());
    }

    private function repeatedSteps(): RecentToolSteps
    {
        return new RecentToolSteps(array_fill(0, 4, new ToolStep('a', 'A', false)));
    }
}
