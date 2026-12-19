<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Budget\Domain;

use DateTimeImmutable;
use DateTimeZone;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Infrastructure\ConfiguredAccounts;
use Intakt\Core\Budget\Contract\StartDecision;
use Intakt\Core\Budget\Contract\Usage;
use Intakt\Core\Budget\Contract\UsageWindow;
use Intakt\Core\Budget\Contract\WindowReading;
use Intakt\Core\Budget\Contract\WindowUse;
use Intakt\Core\Budget\Domain\AccountRoom;
use Intakt\Core\Budget\Domain\ActiveCeilingOverrides;
use Intakt\Core\Budget\Domain\CeilingOverrideRecord;
use Intakt\Core\Budget\Domain\CeilingStartGuard;
use Intakt\Core\Budget\Domain\DecisionReadings;
use Intakt\Core\Budget\Domain\NoCeilingOverrides;
use Intakt\Core\Budget\Domain\PoolPace;
use Intakt\Tests\Core\Budget\CeilingOverridesInMemory;
use Intakt\Tests\Core\Budget\ClockMovingOnEachRead;
use Intakt\Tests\Core\Budget\ReadingsInMemory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\DatePoint;
use Symfony\Component\Clock\MockClock;

#[CoversClass(CeilingStartGuard::class)]
#[CoversClass(StartDecision::class)]
#[CoversClass(ActiveCeilingOverrides::class)]
#[CoversClass(NoCeilingOverrides::class)]
#[CoversClass(DecisionReadings::class)]
#[CoversClass(PoolPace::class)]
#[UsesClass(Account::class)]
#[UsesClass(ConfiguredAccounts::class)]
#[UsesClass(AccountRoom::class)]
#[UsesClass(CeilingOverrideRecord::class)]
#[UsesClass(Usage::class)]
#[UsesClass(UsageWindow::class)]
#[UsesClass(WindowReading::class)]
#[UsesClass(WindowUse::class)]
final class CeilingStartGuardTest extends TestCase
{
    private MockClock $clock;
    private ReadingsInMemory $readings;
    private CeilingOverridesInMemory $overrides;
    // Six days ahead puts the start one day into the week, so the weekly pace is 90 * (24 + 5) / 168 percent, about 15.5.
    private DateTimeImmutable $weekResets;

    public function testAStartIsAdmittedBelowTheFiveHourCeiling(): void
    {
        $this->read(89.9, 10.0);

        self::assertSame(StartDecision::Start, $this->decide(0));
    }

    public function testAStartIsRefusedAtTheDefaultFiveHourCeilingOfNinetyPercent(): void
    {
        $this->read(90.0, 10.0);

        self::assertSame(StartDecision::AtCeiling, $this->decide(0));
    }

    public function testAStartIsRefusedAtTheWeeklyCeiling(): void
    {
        $this->clock->modify('+5 days');
        $this->read(10.0, 90.0);

        self::assertSame(StartDecision::AtCeiling, $this->decide(0));
    }

    public function testTheOwnersCeilingReplacesTheDefault(): void
    {
        $this->read(75.0, 10.0);

        self::assertSame(StartDecision::AtCeiling, $this->decide(0, ['five-hour' => 70.0, 'weekly' => 90.0]));
        self::assertSame(StartDecision::Start, $this->decide(0, ['five-hour' => 80.0, 'weekly' => 90.0]));
    }

    public function testOnTheWeeklyPaceTheFiveHourWindowRunsToItsCeiling(): void
    {
        $this->read(89.0, 15.5);

        self::assertSame(StartDecision::Start, $this->decide(0));
    }

    public function testAheadOfTheWeeklyPaceTheFiveHourCeilingDropsByTheShareThePaceAllows(): void
    {
        $this->read(46.0, 31.0);

        self::assertSame(StartDecision::AtCeiling, $this->decide(0));
    }

    public function testAheadOfTheWeeklyPaceAFiveHourUseBelowTheDroppedCeilingStillStarts(): void
    {
        $this->read(44.0, 31.0);

        self::assertSame(StartDecision::Start, $this->decide(0));
    }

    public function testAStaleReadingAtTheCeilingStillRefusesUntilTheWindowResets(): void
    {
        $this->read(95.0, 10.0);
        $this->clock->sleep(2 * 3600);

        self::assertSame(StartDecision::AtCeiling, $this->decide(0));
    }

    public function testAReadingWhoseResetHasPassedNoLongerRefuses(): void
    {
        $this->read(95.0, 10.0);
        $this->clock->sleep(3 * 3600);

        self::assertSame(StartDecision::Start, $this->decide(0));
    }

    public function testAReadingWithoutResetTimeAtTheCeilingRefusesWithinItsWindowLength(): void
    {
        $this->readWindow(UsageWindow::FiveHour, 95.0, null);
        $this->clock->sleep(UsageWindow::FiveHour->seconds() - 1);

        self::assertSame(StartDecision::AtCeiling, $this->decide(0));
    }

    public function testAReadingWithoutResetTimeOlderThanItsWindowLengthNoLongerRefuses(): void
    {
        $this->readWindow(UsageWindow::FiveHour, 95.0, null);
        $this->clock->sleep(2 * 86400);

        self::assertSame(StartDecision::Start, $this->decide(0));
    }

    public function testWithoutAReadingOneCallStarts(): void
    {
        self::assertSame(StartDecision::Start, $this->decide(0));
    }

    public function testWithoutAReadingASecondParallelStartIsRefused(): void
    {
        self::assertSame(StartDecision::NoTrustedReading, $this->decide(1));
    }

    public function testWithOnlyOneWindowReadASecondParallelStartIsRefused(): void
    {
        $this->readWindow(UsageWindow::FiveHour, 10.0, $this->fiveHourReset());

        self::assertSame(StartDecision::NoTrustedReading, $this->decide(1));
    }

    public function testAReadingOlderThanItsTrustAllowsOnlyOneCallAtATime(): void
    {
        $this->read(10.0, 10.0);
        $this->clock->sleep(CeilingStartGuard::TRUSTED_FOR_SECONDS + 1);

        self::assertSame(StartDecision::Start, $this->decide(0));
        self::assertSame(StartDecision::NoTrustedReading, $this->decide(1));
    }

    public function testASecondParallelStartNeedsAFresherReadingThanTheFirst(): void
    {
        $this->read(10.0, 10.0);
        $this->clock->sleep(CeilingStartGuard::PARALLEL_TRUSTED_FOR_SECONDS + 1);

        self::assertSame(StartDecision::ReadingNotFreshEnough, $this->decide(1));
    }

    public function testASecondParallelStartNeedsAMarginBelowTheCeiling(): void
    {
        $this->read(80.0, 10.0);

        self::assertSame(StartDecision::Start, $this->decide(0));
        self::assertSame(StartDecision::NoMarginForParallelStart, $this->decide(1));
    }

    public function testASecondParallelStartWithAFreshReadingAndAMarginStarts(): void
    {
        $this->read(79.0, 10.0);
        $this->clock->sleep(CeilingStartGuard::PARALLEL_TRUSTED_FOR_SECONDS);

        self::assertSame(StartDecision::Start, $this->decide(2));
    }

    public function testAReadingOfAnotherAccountIsNeverApplied(): void
    {
        $this->readFor(new Account(Provider::ClaudeCode, 'team'), 95.0);
        $this->readFor(new Account(Provider::Anthropic, 'main'), 95.0);
        $this->read(10.0, 10.0);

        self::assertSame(StartDecision::Start, $this->decide(1));
        self::assertSame(StartDecision::AtCeiling, $this->guard()->decide(new Account(Provider::ClaudeCode, 'team'), 0));
    }

    public function testMeasuredUseAloneDecidesSoAWindowMeasuredAtFivePercentAdmitsEveryStart(): void
    {
        $this->read(5.0, 5.0);

        self::assertSame(StartDecision::Start, $this->decide(0));
        self::assertSame(StartDecision::Start, $this->decide(1));
    }

    // 18000 s, because the pace would need 44934 s (50 * 40 / (90 * 90) of the week elapsed, counting the current five hours), but the inferred five-hour reset comes first.
    public function testAShortWindowWithoutResetTimeHeldOnlyByTheWeeklyPaceIsFreeAtItsInferredResetWhenThePaceReleasesLater(): void
    {
        $this->readWindow(UsageWindow::Weekly, 40.0, $this->weekResets);
        $this->readWindow(UsageWindow::FiveHour, 50.0, null);

        $room = $this->guard()->roomOf($this->account());

        self::assertSame([UsageWindow::FiveHour, 18000], [$room->atCeiling, $this->secondsUntil($room->resetsAt)]);
    }

    // 601 s, because at 81% of the week with 47 h 10 min left the pace lifts the short ceiling to exactly 75% after 600 s, and a use at the ceiling still holds the account.
    public function testARisingWeeklyPaceFreesAShortWindowBeforeEitherReset(): void
    {
        $this->readWindow(UsageWindow::Weekly, 81.0, $this->clock->now()->modify('+47 hours 10 minutes'));
        $this->readWindow(UsageWindow::FiveHour, 75.0, $this->clock->now()->modify('+20 minutes'));
        $room = $this->guard()->roomOf($this->account());
        $wait = $this->secondsUntil($room->resetsAt);

        $this->clock->sleep(600);
        $atTheBoundary = $this->guard()->roomOf($this->account())->atCeiling;
        $this->clock->sleep(1);

        self::assertSame([UsageWindow::FiveHour, 601, UsageWindow::FiveHour, null], [$room->atCeiling, $wait, $atTheBoundary, $this->guard()->roomOf($this->account())->atCeiling]);
    }

    // Exact because 5 * 57 / 8100 of the 604800 s week is 21280 s, which the 2680 s elapsed plus the 18000 s short window reach after 600 s, and a use at the paced ceiling still holds the account.
    public function testAPaceHoldReachingItsCeilingExactlyAfterSixHundredSecondsIsReportedFreeAtSixHundredAndOne(): void
    {
        $this->readWindow(UsageWindow::Weekly, 57.0, $this->clock->now()->modify('+602120 seconds'));
        $this->readWindow(UsageWindow::FiveHour, 5.0, $this->clock->now()->modify('+3 hours'));
        $wait = $this->secondsUntil($this->guard()->roomOf($this->account())->resetsAt);

        $this->clock->sleep(600);
        $atTheBoundary = $this->guard()->roomOf($this->account())->atCeiling;
        $this->clock->sleep(1);

        self::assertSame([601, UsageWindow::FiveHour, null], [$wait, $atTheBoundary, $this->guard()->roomOf($this->account())->atCeiling]);
    }

    public function testAPaceHoldIsStillHeldOneSecondBeforeTheReportedWaitAndFreeAtIt(): void
    {
        $this->readWindow(UsageWindow::Weekly, 6.0, $this->clock->now()->modify('+602120 seconds'));
        $this->readWindow(UsageWindow::FiveHour, 49.0, $this->clock->now()->modify('+3 hours'));
        $wait = (int) $this->secondsUntil($this->guard()->roomOf($this->account())->resetsAt);

        $this->clock->sleep($wait - 1);
        $oneSecondBefore = $this->guard()->roomOf($this->account())->atCeiling;
        $this->clock->sleep(1);

        self::assertSame([UsageWindow::FiveHour, null], [$oneSecondBefore, $this->guard()->roomOf($this->account())->atCeiling]);
    }

    public function testAShortWindowWithoutResetTimeAtItsOwnCeilingIsFreeAtItsInferredFiveHourReset(): void
    {
        $this->readWindow(UsageWindow::Weekly, 40.0, $this->weekResets);
        $this->readWindow(UsageWindow::FiveHour, 95.0, null);

        $room = $this->guard()->roomOf($this->account());

        self::assertSame([UsageWindow::FiveHour, 18000], [$room->atCeiling, $this->secondsUntil($room->resetsAt)]);
    }

    public function testAShortReadingWithoutResetIsReleasedAtFiveHoursWhenThePaceWouldReleaseLater(): void
    {
        $ceilings = ['five-hour' => 60.0, 'weekly' => 70.0];
        $this->readWindow(UsageWindow::Weekly, 40.0, $this->weekResets);
        $this->readWindow(UsageWindow::FiveHour, 50.0, null);
        $release = $this->guard($ceilings)->roomOf($this->account())->resetsAt;

        $this->clock->sleep(UsageWindow::FiveHour->seconds() - 1);
        $before = $this->guard($ceilings)->decide($this->account(), 0);
        $this->clock->sleep(1);

        self::assertSame([18000, StartDecision::AtCeiling, StartDecision::Start], [UsageWindow::FiveHour->seconds(), $before, $this->guard($ceilings)->decide($this->account(), 0)]);
        self::assertEquals($this->clock->now(), $release);
    }

    public function testAParallelStartAtTheFreshnessBoundaryReadsTheClockOnce(): void
    {
        $this->read(10.0, 10.0);
        $clock = new class($this->clock) implements ClockInterface {
            public int $reads = 0;

            public function __construct(private readonly MockClock $inner)
            {
            }

            public function now(): DatePoint
            {
                ++$this->reads;
                $at = $this->inner->now();
                $this->inner->sleep(1);

                return $at;
            }

            public function sleep(float|int $seconds): void
            {
                $this->inner->sleep($seconds);
            }

            public function withTimeZone(DateTimeZone|string $timezone): static
            {
                return $this;
            }
        };
        $this->clock->sleep(CeilingStartGuard::PARALLEL_TRUSTED_FOR_SECONDS);
        $decision = new CeilingStartGuard($this->readings, $clock, ['five-hour' => 90.0, 'weekly' => 90.0])->decide($this->account(), 1);

        self::assertSame([StartDecision::Start, 1], [$decision, $clock->reads]);
    }

    public function testARoomDecisionKeepsItsFreshnessAndPaceWhenTheClockMovesDuringTheCall(): void
    {
        $this->readWindow(UsageWindow::Weekly, 6.0, $this->clock->now()->modify('+602120 seconds'));
        $this->readWindow(UsageWindow::FiveHour, 49.0, $this->clock->now()->modify('+3 hours'));
        $this->clock->sleep((int) $this->secondsUntil($this->guard()->roomOf($this->account())->resetsAt) - 1);
        $moving = new class($this->clock) implements ClockInterface {
            public int $reads = 0;

            public function __construct(private readonly MockClock $inner)
            {
            }

            public function now(): DatePoint
            {
                ++$this->reads;
                $at = $this->inner->now();
                $this->inner->sleep(5);

                return $at;
            }

            public function sleep(float|int $seconds): void
            {
                $this->inner->sleep($seconds);
            }

            public function withTimeZone(DateTimeZone|string $timezone): static
            {
                return $this;
            }
        };

        $room = new CeilingStartGuard($this->readings, $moving, ['five-hour' => 90.0, 'weekly' => 90.0])->roomOf($this->account());

        self::assertSame([UsageWindow::FiveHour, true, 1], [$room->atCeiling, $room->trusted, $moving->reads]);
    }

    public function testALongWindowAtItsCeilingResettingInADayIsTheCauseAndTheRelease(): void
    {
        $ceilings = ['five-hour' => 60.0, 'weekly' => 70.0];
        $this->readWindow(UsageWindow::Weekly, 80.0, $this->clock->now()->modify('+1 day'));
        $this->readWindow(UsageWindow::FiveHour, 65.0, null);

        $room = $this->guard($ceilings)->roomOf($this->account());

        self::assertSame([UsageWindow::Weekly, 86400], [$room->atCeiling, $this->secondsUntil($room->resetsAt)]);
    }

    public function testARaisedOverrideAdmitsAboveTheConfiguredCeilingUntilItsExpiry(): void
    {
        $this->read(92.0, 10.0);
        $this->override(UsageWindow::FiveHour, 95.0, $this->clock->now()->modify('+1 hour'));
        $admitted = $this->decide(0);

        $this->clock->sleep(3599);
        $beforeExpiry = $this->decide(0);
        $this->clock->sleep(1);

        self::assertSame([StartDecision::Start, StartDecision::Start, StartDecision::AtCeiling], [$admitted, $beforeExpiry, $this->decide(0)]);
    }

    public function testWithoutAnOverrideTheConfiguredCeilingsDecide(): void
    {
        $this->read(92.0, 10.0);

        self::assertSame(StartDecision::AtCeiling, new CeilingStartGuard($this->readings, $this->clock, ['five-hour' => 90.0, 'weekly' => 90.0])->decide($this->account(), 0));
    }

    public function testALoweredOverrideHoldsTheAccountUntilItsEndWhileTheReadingStaysBelowTheConfiguredCeiling(): void
    {
        $this->read(70.0, 10.0);
        $this->override(UsageWindow::FiveHour, 60.0, $this->clock->now()->modify('+1 hour'));
        $room = $this->guard()->roomOf($this->account());
        $wait = $this->secondsUntil($room->resetsAt);

        $this->clock->sleep(3599);
        $before = $this->decide(0);
        $this->clock->sleep(1);

        self::assertSame([UsageWindow::FiveHour, 3600, StartDecision::AtCeiling, StartDecision::Start], [$room->atCeiling, $wait, $before, $this->decide(0)]);
    }

    // 18000 s, because the reading ages out of its five-hour window an hour before the lowered ceiling ends.
    public function testALoweredSixHourOverrideOnASeventyPercentReadingWithoutResetReleasesAtFiveHours(): void
    {
        $this->readWindow(UsageWindow::Weekly, 10.0, $this->weekResets);
        $this->readWindow(UsageWindow::FiveHour, 70.0, null);
        $this->override(UsageWindow::FiveHour, 60.0, $this->clock->now()->modify('+6 hours'));

        $room = $this->guard()->roomOf($this->account());

        self::assertSame([UsageWindow::FiveHour, 18000], [$room->atCeiling, $this->secondsUntil($room->resetsAt)]);
    }

    // One day into the week the pace is 100 * (24 + 5) / 168 percent, about 17.3, so the short ceiling drops only to about 50.1 instead of 45.1.
    public function testARaisedWeeklyOverrideAlsoRaisesTheWeeklyPaceOfTheShortWindow(): void
    {
        $this->read(46.0, 31.0);
        $this->override(UsageWindow::Weekly, 100.0, $this->clock->now()->modify('+1 day'));

        self::assertSame(StartDecision::Start, $this->decide(0));
    }

    // Fails on head 202c9b3db, because that head took the short reset and the override expiry at two reads of a moving clock.
    public function testAShortResetAtTheExpiryOfARaisedWeeklyOverrideLeavesTheAccountAtCeilingUntilTheWeeklyReset(): void
    {
        $boundary = $this->clock->now()->modify('+10 minutes');
        $weekReset = $this->clock->now()->modify('+1 day');
        $this->readWindow(UsageWindow::Weekly, 92.0, $weekReset);
        $this->readWindow(UsageWindow::FiveHour, 95.0, $boundary);
        $this->override(UsageWindow::Weekly, 95.0, $boundary);
        $this->clock->sleep(599);

        self::assertEquals([StartDecision::AtCeiling, UsageWindow::Weekly, $weekReset, [1, 1]], $this->decidedAndRoomedOnAMovingClock());
    }

    // Fails on head 202c9b3db, because that head took the weekly reset and the override expiry at two reads of a moving clock.
    public function testAWeeklyResetAtTheExpiryOfARaisedShortOverrideLeavesTheAccountAtCeilingUntilTheShortReset(): void
    {
        $boundary = $this->clock->now()->modify('+10 minutes');
        $shortReset = $this->clock->now()->modify('+3 hours');
        $this->readWindow(UsageWindow::Weekly, 95.0, $boundary);
        $this->readWindow(UsageWindow::FiveHour, 92.0, $shortReset);
        $this->override(UsageWindow::FiveHour, 95.0, $boundary);
        $this->clock->sleep(599);

        self::assertEquals([StartDecision::AtCeiling, UsageWindow::FiveHour, $shortReset, [1, 1]], $this->decidedAndRoomedOnAMovingClock());
    }

    // Fails on head 85d687801, because that head aged the reading at a later read of the clock than the one it looked up the override with.
    public function testAShortReadingWithoutResetAgingOutAtTheExpiryOfARaisedWeeklyOverrideStaysAtCeiling(): void
    {
        $this->readWindow(UsageWindow::Weekly, 92.0, $this->clock->now()->modify('+1 day'));
        $this->readWindow(UsageWindow::FiveHour, 95.0, null);
        $this->override(UsageWindow::Weekly, 95.0, $this->clock->now()->modify('+5 hours'));
        $this->clock->sleep(UsageWindow::FiveHour->seconds() - 1);
        $moving = new ClockMovingOnEachRead(new MockClock($this->clock->now()), 1);

        $decision = $this->guardOn($moving)->decide($this->account(), 0);
        $this->clock->sleep(1);

        self::assertSame([StartDecision::AtCeiling, 1, StartDecision::AtCeiling], [$decision, $moving->reads, $this->decide(0)]);
    }

    public function testAReadingExactlyAtItsTrustLimitStillCountsWhenTheClockMovesOnEachRead(): void
    {
        $this->read(10.0, 10.0);
        $this->clock->sleep(CeilingStartGuard::TRUSTED_FOR_SECONDS);

        $atTheLimit = $this->guardOn(new ClockMovingOnEachRead(new MockClock($this->clock->now()), 1))->decide($this->account(), 1);
        $this->clock->sleep(1);

        self::assertSame([StartDecision::ReadingNotFreshEnough, StartDecision::NoTrustedReading], [$atTheLimit, $this->guardOn(new ClockMovingOnEachRead(new MockClock($this->clock->now()), 1))->decide($this->account(), 1)]);
    }

    // Fails on head d57ab70f6, because that head searched the release over the trusted readings only and reported the short reset an hour ahead.
    public function testAStaleWeeklyReadingAtTheCeilingSetsTheReleaseOfAnAccountHeldByAFreshShortReading(): void
    {
        $weekReset = $this->clock->now()->modify('+2 days');
        $this->readWindow(UsageWindow::Weekly, 95.0, $weekReset);
        $this->clock->sleep(40 * 60);
        $this->readWindow(UsageWindow::FiveHour, 95.0, $this->clock->now()->modify('+1 hour'));
        $room = $this->guard()->roomOf($this->account());

        self::assertEquals([UsageWindow::Weekly, $weekReset, false], [$room->atCeiling, $room->resetsAt, $room->trusted]);
        self::assertSame([StartDecision::AtCeiling, StartDecision::Start], $this->decidedAroundTheReleaseOf($room));
    }

    // 3961 s, because the short ceiling paced by 6% of the week reaches 55% only after 3960 s, long after both readings have lost their trust at 1800 s.
    public function testAPaceHoldOutlastingTheTrustOfItsReadingsStartsExactlyAtTheReportedRelease(): void
    {
        $this->readWindow(UsageWindow::Weekly, 6.0, $this->clock->now()->modify('+602120 seconds'));
        $this->readWindow(UsageWindow::FiveHour, 55.0, $this->clock->now()->modify('+3 hours'));
        $room = $this->guard()->roomOf($this->account());

        self::assertSame([UsageWindow::FiveHour, 3961], [$room->atCeiling, $this->secondsUntil($room->resetsAt)]);
        self::assertSame([StartDecision::AtCeiling, StartDecision::Start], $this->decidedAroundTheReleaseOf($room));
    }

    public function testARisingWeeklyPaceIsHeldOneSecondBeforeTheReportedReleaseAndStartsAtIt(): void
    {
        $this->readWindow(UsageWindow::Weekly, 81.0, $this->clock->now()->modify('+47 hours 10 minutes'));
        $this->readWindow(UsageWindow::FiveHour, 75.0, $this->clock->now()->modify('+20 minutes'));
        $room = $this->guard()->roomOf($this->account());

        self::assertSame([UsageWindow::FiveHour, 601], [$room->atCeiling, $this->secondsUntil($room->resetsAt)]);
        self::assertSame([StartDecision::AtCeiling, StartDecision::Start], $this->decidedAroundTheReleaseOf($room));
    }

    // Fails on head d57ab70f6, because that head reported the reset itself, half a second into a second at which the reading still holds.
    public function testAResetWithinASecondIsReportedAtTheNextWholeSecond(): void
    {
        $this->readWindow(UsageWindow::Weekly, 10.0, $this->weekResets);
        $this->readWindow(UsageWindow::FiveHour, 95.0, $this->clock->now()->modify('+3600 seconds +500000 microseconds'));
        $room = $this->guard()->roomOf($this->account());

        self::assertSame([UsageWindow::FiveHour, 3601], [$room->atCeiling, $this->secondsUntil($room->resetsAt)]);
        self::assertSame([StartDecision::AtCeiling, StartDecision::Start], $this->decidedAroundTheReleaseOf($room));
    }

    // With a weekly ceiling of 84 the pace is exactly 14.5 for the week resetting in six days and 26.5 for the one resetting in five, so 30 and 11 are 15.5 ahead and 15.5 behind: a mean gap of zero.
    public function testTwoAccountsWhoseMeanGapIsZeroLeaveTheShortCeilingUnchanged(): void
    {
        $this->readPooled(30.0, 11.0);

        self::assertSame(StartDecision::Start, $this->pooledGuard(['five-hour' => 90.0, 'weekly' => 84.0])->decide($this->account(), 0));
    }

    // 11.5 puts the mean half a point ahead, so the short ceiling drops to 90 * 41 / 41.5, about 88.9.
    public function testTwoAccountsWhoseMeanGapIsAheadOfPaceLowerTheShortCeiling(): void
    {
        $this->readPooled(30.0, 11.5);

        self::assertSame(StartDecision::AtCeiling, $this->pooledGuard(['five-hour' => 90.0, 'weekly' => 84.0])->decide($this->account(), 0));
    }

    public function testAnAccountAheadOfItsPaceIsNotSlowedWhileAnotherAccountBehindOffsetsItsGap(): void
    {
        $this->readPooled(31.0, 10.0);

        self::assertSame([StartDecision::AtCeiling, StartDecision::Start], [$this->decide(0), $this->pooledGuard()->decide($this->account(), 0)]);
    }

    public function testAnHourOldReadingWithoutUseCannotOffsetAFreshPeerFarAheadOfPace(): void
    {
        $this->read(50.0, 0.0);
        $this->clock->sleep(3600);
        $this->readings->record(new WindowReading($this->peer(), UsageWindow::Weekly, new Usage(60.0, $this->weekResets)));

        self::assertSame(StartDecision::AtCeiling, $this->pooledGuard()->decide($this->account(), 0));
    }

    // About 46.7 is the short ceiling the account's own 31% allows an hour later, while the old peer at 0% would have pulled the mean behind its pace.
    public function testWithNoTrustedReadingInThePoolTheAccountIsPacedAloneOnItsOwnReading(): void
    {
        $this->read(50.0, 31.0);
        $this->readings->record(new WindowReading($this->peer(), UsageWindow::Weekly, new Usage(0.0, $this->weekResets)));
        $this->clock->sleep(3600);

        self::assertSame(StartDecision::AtCeiling, $this->pooledGuard()->decide($this->account(), 0));
    }

    // At 08:00 the account's 10% is behind its pace of about 15.5, while the peer's 80% read at 10:00 would put the pool far ahead and drop the short ceiling to about 43.9.
    public function testAPeerWeeklyReadingTakenAfterTheDecisionDoesNotPaceIt(): void
    {
        $decidedAt = new MockClock($this->clock->now());
        $this->read(82.0, 10.0);
        $this->clock->sleep(7200);
        $this->readings->record(new WindowReading($this->peer(), UsageWindow::Weekly, new Usage(80.0, $decidedAt->now()->modify('+5 days'))));

        self::assertSame(StartDecision::Start, $this->pooledGuardOn($decidedAt)->decide($this->account(), 0));
    }

    public function testTheAccountsOwnWeeklyReadingTakenAfterTheDecisionDoesNotPaceIt(): void
    {
        $decidedAt = new MockClock($this->clock->now());
        $this->readWindow(UsageWindow::FiveHour, 82.0, $this->fiveHourReset());
        $this->clock->sleep(7200);
        $this->readWindow(UsageWindow::Weekly, 80.0, $this->weekResets);

        self::assertSame(StartDecision::Start, $this->pooledGuardOn($decidedAt)->decide($this->account(), 0));
    }

    public function testAPeerReadingExactlyAtItsTrustLimitStillCountsWhenTheClockMovesOnEachRead(): void
    {
        $this->readings->record(new WindowReading($this->peer(), UsageWindow::Weekly, new Usage(60.0, $this->weekResets)));
        $this->clock->sleep(CeilingStartGuard::TRUSTED_FOR_SECONDS);
        $this->read(50.0, 0.0);

        $atTheLimit = $this->pooledGuardOn(new ClockMovingOnEachRead(new MockClock($this->clock->now()), 1))->decide($this->account(), 0);
        $this->clock->sleep(1);

        self::assertSame([StartDecision::AtCeiling, StartDecision::Start], [$atTheLimit, $this->pooledGuardOn(new ClockMovingOnEachRead(new MockClock($this->clock->now()), 1))->decide($this->account(), 0)]);
    }

    // 1801 s, because the weekly reset at 600 s ends the hard hold, the fresh peer far ahead of pace then holds the short window, and only its trust loss one second past 1800 s frees it.
    public function testTheOwnWeeklyResetHandsTheHoldToThePoolsPaceUntilThePeersReadingLeavesItsTrust(): void
    {
        $this->readWindow(UsageWindow::Weekly, 95.0, $this->clock->now()->modify('+10 minutes'));
        $this->readWindow(UsageWindow::FiveHour, 50.0, $this->fiveHourReset());
        $this->readings->record(new WindowReading($this->peer(), UsageWindow::Weekly, new Usage(60.0, $this->weekResets)));
        $room = $this->pooledGuard()->roomOf($this->account());

        self::assertSame([UsageWindow::FiveHour, 1801], [$room->atCeiling, $this->secondsUntil($room->resetsAt)]);
        self::assertSame([StartDecision::AtCeiling, StartDecision::Start], $this->pooledDecisionsAroundTheReleaseOf($room));
    }

    // The account alone at 20% against a pace of about 15.5 would stay held for hours; with the peer's 29% against its pace of about 28.4 the pool's rising pace frees it after 394 s.
    public function testARisingPoolPaceIsHeldOneSecondBeforeTheReportedReleaseAndStartsAtIt(): void
    {
        $this->read(80.9, 20.0);
        $this->readings->record(new WindowReading($this->peer(), UsageWindow::Weekly, new Usage(29.0, $this->clock->now()->modify('+5 days'))));
        $room = $this->pooledGuard()->roomOf($this->account());

        self::assertSame([UsageWindow::FiveHour, 394], [$room->atCeiling, $this->secondsUntil($room->resetsAt)]);
        self::assertSame([StartDecision::AtCeiling, StartDecision::Start], $this->pooledDecisionsAroundTheReleaseOf($room));
    }

    // 600 s, because the peer's 99% is 9 points ahead of its full pace of 90 while the account's 10% is only about 5.5 behind its pace, so the pool is ahead until the peer's week resets.
    public function testAPeersWeeklyResetReleasesAnAccountItsPaceHeld(): void
    {
        $this->read(88.0, 10.0);
        $this->readings->record(new WindowReading($this->peer(), UsageWindow::Weekly, new Usage(99.0, $this->clock->now()->modify('+10 minutes'))));
        $room = $this->pooledGuard()->roomOf($this->account());

        self::assertSame([UsageWindow::FiveHour, 600], [$room->atCeiling, $this->secondsUntil($room->resetsAt)]);
        self::assertSame([StartDecision::AtCeiling, StartDecision::Start], $this->pooledDecisionsAroundTheReleaseOf($room));
    }

    // The peer's override of 50 lowers its pace to about 8.6, so its 20% is far ahead until the override expires at 600 s and its pace returns to about 15.5.
    public function testAPeersOverrideExpiryReleasesAnAccountItsPaceHeld(): void
    {
        $this->read(88.0, 10.0);
        $this->readings->record(new WindowReading($this->peer(), UsageWindow::Weekly, new Usage(20.0, $this->weekResets)));
        $this->overrides->place(new CeilingOverrideRecord($this->peer(), UsageWindow::Weekly, 50.0, $this->clock->now()->modify('+10 minutes'), $this->clock->now()));
        $room = $this->pooledGuard()->roomOf($this->account());

        self::assertSame([UsageWindow::FiveHour, 600], [$room->atCeiling, $this->secondsUntil($room->resetsAt)]);
        self::assertSame([StartDecision::AtCeiling, StartDecision::Start], $this->pooledDecisionsAroundTheReleaseOf($room));
    }

    // The rising pool pace frees the account at about 81 s, the 800 s old peer leaves the trust at 1001 s and holds it again, so after a cooldown ending at 1200 s only the short window's reset at 3 hours frees it.
    public function testAReleaseSearchedFromACooldownEndSkipsAPooledReleaseThatEndsBeforeIt(): void
    {
        $this->readings->record(new WindowReading($this->peer(), UsageWindow::Weekly, new Usage(10.0, $this->weekResets)));
        $this->clock->sleep(800);
        $this->read(70.5, 30.0);
        $freedEarly = $this->secondsUntil($this->pooledGuard()->roomOf($this->account())->resetsAt);
        $room = $this->pooledGuard()->roomOf($this->account(), $this->clock->now()->modify('+1200 seconds'));

        self::assertLessThan(1200, $freedEarly);
        self::assertSame([UsageWindow::FiveHour, 10800], [$room->atCeiling, $this->secondsUntil($room->resetsAt)]);
        self::assertSame([StartDecision::AtCeiling, StartDecision::Start], $this->pooledDecisionsAroundTheReleaseOf($room));
    }

    // The pool's pace admits the account now, the 800 s old peer leaves the trust at 1001 s and the account's own pace holds it, so after a cooldown ending at 1200 s only the short window's reset at 3 hours frees it.
    public function testAnAccountFreeNowButHeldWhenItsCooldownEndsIsReleasedOnlyAtTheNextRelease(): void
    {
        $this->readings->record(new WindowReading($this->peer(), UsageWindow::Weekly, new Usage(10.0, $this->weekResets)));
        $this->clock->sleep(800);
        $this->read(70.0, 30.0);
        $freeNow = $this->pooledGuard()->decide($this->account(), 0);
        $room = $this->pooledGuard()->roomOf($this->account(), $this->clock->now()->modify('+1200 seconds'));

        self::assertSame(StartDecision::Start, $freeNow);
        self::assertSame([UsageWindow::FiveHour, 10800], [$room->atCeiling, $this->secondsUntil($room->resetsAt)]);
        self::assertSame([StartDecision::AtCeiling, StartDecision::Start], $this->pooledDecisionsAroundTheReleaseOf($room));
    }

    // The rising pool pace frees the account at 881 s, and both readings stay trusted to 1800 s, so a cooldown ending at 1000 s is the release.
    public function testACooldownEndingWhileThePoolsPaceAdmitsIsTheRelease(): void
    {
        $this->read(70.5, 20.0);
        $this->readings->record(new WindowReading($this->peer(), UsageWindow::Weekly, new Usage(20.0, $this->weekResets)));
        $room = $this->pooledGuard()->roomOf($this->account(), $this->clock->now()->modify('+1000 seconds'));

        self::assertSame([UsageWindow::FiveHour, 1000], [$room->atCeiling, $this->secondsUntil($room->resetsAt)]);
    }

    public function testRaisingTheCeilingThatHoldsTheAccountRelievesIt(): void
    {
        $this->read(91.0, 10.0);

        self::assertTrue($this->guard()->relievedBy($this->proposed(UsageWindow::FiveHour, 95.0)));
    }

    public function testRaisingOneCeilingIsNoReliefWhileTheOtherStillHoldsTheAccount(): void
    {
        $this->read(91.0, 91.0);

        self::assertFalse($this->guard()->relievedBy($this->proposed(UsageWindow::FiveHour, 95.0)));
    }

    public function testRaisingACeilingIsNoReliefForAnAccountThatAlreadyHasRoom(): void
    {
        $this->read(80.0, 10.0);

        self::assertFalse($this->guard()->relievedBy($this->proposed(UsageWindow::FiveHour, 95.0)));
    }

    public function testACeilingRaisedTooLittleIsNoRelief(): void
    {
        $this->read(91.0, 10.0);

        self::assertFalse($this->guard()->relievedBy($this->proposed(UsageWindow::FiveHour, 91.0)));
    }

    // The weekly reading of 20 is ahead of a pace of about 15.5, so the paced five-hour ceiling is about 69.9; a weekly ceiling of 95 raises it to about 73.8.
    public function testRaisingTheWeeklyCeilingRelievesAnAccountHeldByThePacedFiveHourCeiling(): void
    {
        $this->read(70.5, 20.0);

        self::assertTrue($this->guard()->relievedBy($this->proposed(UsageWindow::Weekly, 95.0)));
    }

    public function testAnOverrideInForceCountsOnTheSideWithoutTheProposedOne(): void
    {
        $this->read(91.0, 10.0);
        $this->override(UsageWindow::FiveHour, 92.0, $this->clock->now()->modify('+1 hour'));

        self::assertFalse($this->guard()->relievedBy($this->proposed(UsageWindow::FiveHour, 95.0)));
    }

    public function testOnlyAStartDecisionAdmits(): void
    {
        $admitting = array_filter(StartDecision::cases(), static fn (StartDecision $decision): bool => $decision->admits());

        self::assertSame([StartDecision::Start], array_values($admitting));
    }

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-11-02 08:00:00 UTC');
        $this->readings = new ReadingsInMemory($this->clock);
        $this->overrides = new CeilingOverridesInMemory();
        $this->weekResets = $this->clock->now()->modify('+6 days');
    }

    private function read(float $fiveHour, float $weekly): void
    {
        $this->readWindow(UsageWindow::FiveHour, $fiveHour, $this->fiveHourReset());
        $this->readWindow(UsageWindow::Weekly, $weekly, $this->weekResets);
    }

    /**
     * @param array<string, float> $ceilings
     */
    private function decide(int $callsRunning, array $ceilings = ['five-hour' => 90.0, 'weekly' => 90.0]): StartDecision
    {
        return $this->guard($ceilings)->decide($this->account(), $callsRunning);
    }

    private function readFor(Account $account, float $percent): void
    {
        foreach (UsageWindow::cases() as $window) {
            $this->readings->record(new WindowReading($account, $window, new Usage($percent, $this->fiveHourReset())));
        }
    }

    /**
     * @param array<string, float> $ceilings
     */
    private function guard(array $ceilings = ['five-hour' => 90.0, 'weekly' => 90.0]): CeilingStartGuard
    {
        return new CeilingStartGuard($this->readings, $this->clock, $ceilings, $this->overrides);
    }

    private function guardOn(ClockInterface $clock): CeilingStartGuard
    {
        return new CeilingStartGuard($this->readings, $clock, ['five-hour' => 90.0, 'weekly' => 90.0], $this->overrides);
    }

    private function override(UsageWindow $window, float $ceiling, DateTimeImmutable $until): void
    {
        $this->overrides->place(new CeilingOverrideRecord($this->account(), $window, $ceiling, $until, $this->clock->now()));
    }

    // Not placed, because relievedBy() judges an override before it is stored.
    private function proposed(UsageWindow $window, float $ceiling): CeilingOverrideRecord
    {
        return new CeilingOverrideRecord($this->account(), $window, $ceiling, $this->clock->now()->modify('+1 hour'), $this->clock->now());
    }

    // Each call gets its own clock that moves a second on every read, so a decision that read the clock twice would mix the instants on both sides of the boundary.
    /**
     * @return array{StartDecision, ?UsageWindow, ?DateTimeImmutable, list<int>}
     */
    private function decidedAndRoomedOnAMovingClock(): array
    {
        $deciding = new ClockMovingOnEachRead(new MockClock($this->clock->now()), 1);
        $rooming = new ClockMovingOnEachRead(new MockClock($this->clock->now()), 1);
        $decision = $this->guardOn($deciding)->decide($this->account(), 0);
        $room = $this->guardOn($rooming)->roomOf($this->account());

        return [$decision, $room->atCeiling, $room->resetsAt, [$deciding->reads, $rooming->reads]];
    }

    /**
     * @return list<StartDecision>
     */
    private function decidedAroundTheReleaseOf(AccountRoom $room): array
    {
        self::assertInstanceOf(DateTimeImmutable::class, $room->resetsAt);
        $this->clock->sleep((int) $this->secondsUntil($room->resetsAt) - 1);
        $before = $this->decide(0);
        $this->clock->sleep(1);

        return [$before, $this->decide(0)];
    }

    // The peer's week resets a day before the account's, so its pace is a day further on.
    private function readPooled(float $weekly, float $peerWeekly): void
    {
        $this->read(89.9, $weekly);
        $this->readings->record(new WindowReading($this->peer(), UsageWindow::Weekly, new Usage($peerWeekly, $this->clock->now()->modify('+5 days'))));
    }

    /**
     * @param array<string, float> $ceilings
     */
    private function pooledGuard(array $ceilings = ['five-hour' => 90.0, 'weekly' => 90.0]): CeilingStartGuard
    {
        return new CeilingStartGuard($this->readings, $this->clock, $ceilings, $this->overrides, $this->pool());
    }

    private function pooledGuardOn(ClockInterface $clock): CeilingStartGuard
    {
        return new CeilingStartGuard($this->readings, $clock, ['five-hour' => 90.0, 'weekly' => 90.0], $this->overrides, $this->pool());
    }

    private function pool(): ConfiguredAccounts
    {
        return new ConfiguredAccounts(['claude_code' => ['main', 'team'], 'codex' => ['default']]);
    }

    private function peer(): Account
    {
        return new Account(Provider::ClaudeCode, 'team');
    }

    /**
     * @return list<StartDecision>
     */
    private function pooledDecisionsAroundTheReleaseOf(AccountRoom $room): array
    {
        self::assertInstanceOf(DateTimeImmutable::class, $room->resetsAt);
        $this->clock->sleep((int) $this->secondsUntil($room->resetsAt) - 1);
        $before = $this->pooledGuard()->decide($this->account(), 0);
        $this->clock->sleep(1);

        return [$before, $this->pooledGuard()->decide($this->account(), 0)];
    }

    private function readWindow(UsageWindow $window, float $percent, ?DateTimeImmutable $resetsAt): void
    {
        $this->readings->record(new WindowReading($this->account(), $window, new Usage($percent, $resetsAt)));
    }

    private function fiveHourReset(): DateTimeImmutable
    {
        return $this->clock->now()->modify('+3 hours');
    }

    private function account(): Account
    {
        return new Account(Provider::ClaudeCode, 'main');
    }

    private function secondsUntil(?DateTimeImmutable $moment): ?int
    {
        return $moment instanceof DateTimeImmutable ? $moment->getTimestamp() - $this->clock->now()->getTimestamp() : null;
    }
}
