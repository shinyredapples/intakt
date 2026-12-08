<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Budget\Domain;

use DateTimeImmutable;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Budget\Contract\StartDecision;
use Intakt\Core\Budget\Contract\Usage;
use Intakt\Core\Budget\Contract\UsageWindow;
use Intakt\Core\Budget\Contract\WindowReading;
use Intakt\Core\Budget\Contract\WindowUse;
use Intakt\Core\Budget\Domain\AccountRoom;
use Intakt\Core\Budget\Domain\CeilingStartGuard;
use Intakt\Core\Budget\Domain\CurrentUses;
use Intakt\Core\Budget\Domain\WeekPace;
use Intakt\Tests\Core\Budget\AccountsInMemory;
use Intakt\Tests\Core\Budget\ClockTickingAMillisecondPerRead;
use Intakt\Tests\Core\Budget\ReadingsInMemory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

#[CoversClass(CeilingStartGuard::class)]
#[CoversClass(StartDecision::class)]
#[UsesClass(Account::class)]
#[UsesClass(AccountRoom::class)]
#[UsesClass(CurrentUses::class)]
#[UsesClass(WeekPace::class)]
#[UsesClass(Usage::class)]
#[UsesClass(UsageWindow::class)]
#[UsesClass(WindowReading::class)]
#[UsesClass(WindowUse::class)]
final class CeilingStartGuardTest extends TestCase
{
    private MockClock $clock;
    private ReadingsInMemory $readings;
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

    // 15067 s, because the pace needs 40 * 40 / (90 * 90) of the week elapsed, counting the current five hours: 119466.7 s against 104400 s now.
    public function testAShortWindowWithoutResetTimeHeldOnlyByTheWeeklyPaceIsFreeOnceThePaceCatchesUp(): void
    {
        $this->readWindow(UsageWindow::Weekly, 40.0, $this->weekResets);
        $this->readWindow(UsageWindow::FiveHour, 40.0, null);

        $room = $this->guard()->roomOf($this->account());

        self::assertSame([UsageWindow::FiveHour, 15067], [$room->atCeiling, $this->secondsUntil($room->resetsAt)]);
    }

    // The pace would catch up only after 44934 s, but the reading stops counting after the five hours its window is long.
    public function testAShortWindowWithoutResetTimeHeldByTheWeeklyPaceIsFreeAtTheLatestOnceItsLengthHasPassed(): void
    {
        $this->readWindow(UsageWindow::Weekly, 40.0, $this->weekResets);
        $this->readWindow(UsageWindow::FiveHour, 50.0, null);

        $room = $this->guard()->roomOf($this->account());

        self::assertSame([UsageWindow::FiveHour, UsageWindow::FiveHour->seconds()], [$room->atCeiling, $this->secondsUntil($room->resetsAt)]);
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

    public function testAShortWindowWithoutResetTimeAtItsOwnCeilingIsFreeOnceItsLengthHasPassed(): void
    {
        $this->readWindow(UsageWindow::Weekly, 40.0, $this->weekResets);
        $this->readWindow(UsageWindow::FiveHour, 95.0, null);

        $room = $this->guard()->roomOf($this->account());

        self::assertSame([UsageWindow::FiveHour, UsageWindow::FiveHour->seconds()], [$room->atCeiling, $this->secondsUntil($room->resetsAt)]);
    }

    public function testAResetAFractionIntoASecondIsReportedAtTheNextWholeSecond(): void
    {
        $this->readWindow(UsageWindow::Weekly, 95.0, $this->clock->now()->modify('+90 seconds +1 microsecond'));

        self::assertSame(91, $this->secondsUntil($this->guard()->roomOf($this->account())->resetsAt));
        $this->clock->sleep(90);
        self::assertSame(StartDecision::AtCeiling, $this->decidePooled());
    }

    public function testOnlyAStartDecisionAdmits(): void
    {
        $admitting = array_filter(StartDecision::cases(), static fn (StartDecision $decision): bool => $decision->admits());

        self::assertSame([StartDecision::Start], array_values($admitting));
    }

    public function testOneAccountAheadOfItsPaceDoesNotSlowThePoolWhileAnotherIsFarBehind(): void
    {
        $this->readPool(31.0, 0.0, 80.0);

        self::assertSame(StartDecision::Start, $this->decidePooled());
    }

    public function testAPoolWhoseMeanIsAheadOfItsPaceDropsTheFiveHourCeiling(): void
    {
        $this->readPool(31.0, 20.0, 80.0);

        self::assertSame(StartDecision::AtCeiling, $this->decidePooled());
    }

    public function testAPoolWhoseMeanIsExactlyOnItsPaceRunsToTheCeiling(): void
    {
        $this->clock->modify('+55 hours');
        $this->readPool(55.0, 35.0, 89.9);

        self::assertSame(StartDecision::Start, $this->decidePooled());
    }

    public function testAPoolJustAboveItsPaceDropsTheCeiling(): void
    {
        $this->clock->modify('+55 hours');
        $this->readPool(55.0, 35.2, 89.9);

        self::assertSame(StartDecision::AtCeiling, $this->decidePooled());
    }

    public function testEachAccountIsJudgedAgainstTheElapsedShareOfItsOwnWeek(): void
    {
        $this->readings->record(new WindowReading($this->account(), UsageWindow::Weekly, new Usage(31.0, $this->weekResets)));
        $this->readings->record(new WindowReading($this->account(), UsageWindow::FiveHour, new Usage(80.0, $this->fiveHourReset())));
        $this->readings->record(new WindowReading($this->other(), UsageWindow::Weekly, new Usage(31.0, $this->clock->now()->modify('+2 days'))));

        self::assertSame(StartDecision::Start, $this->decidePooled());
    }

    public function testAnAccountWhoseWeekHasResetLeavesThePool(): void
    {
        $this->readPool(31.0, 5.0, 80.0);
        $this->readings->record(new WindowReading($this->other(), UsageWindow::Weekly, new Usage(5.0, $this->clock->now()->modify('-1 hour'))));

        self::assertSame(StartDecision::AtCeiling, $this->decidePooled());
    }

    public function testAnAccountWithoutAResetTimeLeavesThePool(): void
    {
        $this->readPool(31.0, 5.0, 80.0);
        $this->readings->record(new WindowReading($this->other(), UsageWindow::Weekly, new Usage(5.0, null)));

        self::assertSame(StartDecision::AtCeiling, $this->decidePooled());
    }

    public function testAnAccountWithoutAWeeklyReadingLeavesThePool(): void
    {
        $this->readWindow(UsageWindow::Weekly, 31.0, $this->weekResets);
        $this->readWindow(UsageWindow::FiveHour, 80.0, $this->fiveHourReset());

        self::assertSame(StartDecision::AtCeiling, $this->decidePooled());
    }

    public function testThePoolsPaceReleasesAHeldWindowWhenItsMeanFallsBehindThePace(): void
    {
        $this->readPool(31.0, 20.0, 80.0);

        $room = $this->guard()->roomOf($this->account());

        self::assertSame(UsageWindow::FiveHour, $room->atCeiling);
        $release = $room->resetsAt;
        self::assertInstanceOf(DateTimeImmutable::class, $release);
        $this->clock->modify('@'.($release->getTimestamp() - 1));
        self::assertSame(StartDecision::AtCeiling, $this->decidePooled());
        $this->clock->modify('@'.$release->getTimestamp());
        self::assertSame(StartDecision::Start, $this->decidePooled());
    }

    public function testAnotherAccountsReadingAtTheTrustLimitStillCountsInThePool(): void
    {
        $this->readPool(31.0, 0.0, 80.0);
        $this->clock->modify('+'.CeilingStartGuard::TRUSTED_FOR_SECONDS.' seconds');

        self::assertSame(StartDecision::Start, $this->decidePooled());
    }

    public function testAnotherAccountsReadingPastTheTrustLimitLeavesThePool(): void
    {
        $this->readPool(31.0, 0.0, 80.0);
        $this->clock->modify('+'.(CeilingStartGuard::TRUSTED_FOR_SECONDS + 1).' seconds');

        self::assertSame(StartDecision::AtCeiling, $this->decidePooled());
    }

    public function testAHeldWindowIsNotReportedFreeAtItsOwnWeeklyResetWhileAnotherAccountKeepsThePoolAhead(): void
    {
        $this->readWindow(UsageWindow::Weekly, 0.0, $this->clock->now()->modify('+10 minutes'));
        $this->readWindow(UsageWindow::FiveHour, 88.0, $this->fiveHourReset());
        $this->readings->record(new WindowReading($this->other(), UsageWindow::Weekly, new Usage(99.0, $this->clock->now()->modify('+6 days 23 hours'))));

        $release = $this->guard()->roomOf($this->account())->resetsAt;

        self::assertInstanceOf(DateTimeImmutable::class, $release);
        $this->clock->modify('@'.($release->getTimestamp() - 1));
        self::assertSame(StartDecision::AtCeiling, $this->decidePooled());
        $this->clock->modify('@'.$release->getTimestamp());
        self::assertSame(StartDecision::Start, $this->decidePooled());
    }

    public function testAHeldWindowIsReportedFreeWhenTheWeekOfTheAccountThatKeepsThePoolAheadResets(): void
    {
        $peerResets = $this->clock->now()->modify('+10 minutes');
        $this->readWindow(UsageWindow::FiveHour, 85.0, $this->clock->now()->modify('+2 hours'));
        $this->readings->record(new WindowReading($this->other(), UsageWindow::Weekly, new Usage(99.0, $peerResets)));

        $room = $this->guard()->roomOf($this->account());

        self::assertSame(600, $this->secondsUntil($room->resetsAt));
        $this->clock->modify('-1 second +10 minutes');
        self::assertSame(StartDecision::AtCeiling, $this->decidePooled());
        $this->clock->modify('+1 second');
        self::assertSame(StartDecision::Start, $this->decidePooled());
    }

    public function testAnHourOldReadingOfTheAccountsOwnWeekDoesNotDiluteAFreshReadingAheadOfPace(): void
    {
        $this->readWindow(UsageWindow::Weekly, 0.0, $this->weekResets);
        $this->clock->modify('+1 hour');
        $this->readings->record(new WindowReading($this->other(), UsageWindow::Weekly, new Usage(31.0, $this->weekResets)));
        $this->readWindow(UsageWindow::FiveHour, 80.0, $this->fiveHourReset());

        self::assertSame(StartDecision::AtCeiling, $this->decidePooled());
    }

    public function testWithNoTrustedReadingInThePoolTheAccountIsPacedAloneOnItsOwnOldReading(): void
    {
        $this->readPool(31.0, 0.0, 80.0);
        $this->clock->modify('+1 hour');

        self::assertSame(StartDecision::AtCeiling, $this->decidePooled());
    }

    public function testWithNoTrustedReadingInThePoolAnOwnOldReadingBehindPaceRunsToTheCeiling(): void
    {
        $this->readPool(10.0, 50.0, 80.0);
        $this->clock->modify('+1 hour');

        self::assertSame(StartDecision::Start, $this->decidePooled());
    }

    public function testAReadingExactlyAtTheTrustLimitCountsWhileTheClockTicksDuringTheDecision(): void
    {
        $this->readings->record(new WindowReading($this->other(), UsageWindow::Weekly, new Usage(0.0, $this->weekResets)));
        $this->clock->modify('+'.CeilingStartGuard::TRUSTED_FOR_SECONDS.' seconds');
        $this->readWindow(UsageWindow::Weekly, 31.0, $this->weekResets);
        $this->readWindow(UsageWindow::FiveHour, 80.0, $this->fiveHourReset());
        $guard = new CeilingStartGuard($this->readings, new ClockTickingAMillisecondPerRead($this->clock), ['five-hour' => 90.0, 'weekly' => 90.0], new AccountsInMemory($this->account(), $this->other()));

        self::assertSame(StartDecision::Start, $guard->decide($this->account(), 0));
    }

    // The own week at its ceiling holds until 08:10; its reset leaves only the other account, far ahead, so the pace hold comes back until that reading leaves trust at 08:30:01.
    public function testAReleaseAtTheAccountsOwnWeeklyResetIsNotReportedWhileThePaceHoldComesBackThere(): void
    {
        $this->readWindow(UsageWindow::Weekly, 90.0, $this->clock->now()->modify('+10 minutes'));
        $this->readWindow(UsageWindow::FiveHour, 44.42, $this->fiveHourReset());
        $this->readings->record(new WindowReading($this->other(), UsageWindow::Weekly, new Usage(99.0, $this->clock->now()->modify('+6 days 23 hours'))));

        $room = $this->guard()->roomOf($this->account());

        self::assertSame([UsageWindow::FiveHour, CeilingStartGuard::TRUSTED_FOR_SECONDS + 1], [$room->atCeiling, $this->secondsUntil($room->resetsAt)]);
        $this->clock->modify('+'.CeilingStartGuard::TRUSTED_FOR_SECONDS.' seconds');
        self::assertSame(StartDecision::AtCeiling, $this->decidePooled());
        $this->clock->modify('+1 second');
        self::assertSame(StartDecision::Start, $this->decidePooled());
    }

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-11-02 08:00:00 UTC');
        $this->readings = new ReadingsInMemory($this->clock);
        $this->weekResets = $this->clock->now()->modify('+6 days');
    }

    private function read(float $fiveHour, float $weekly): void
    {
        $this->readWindow(UsageWindow::FiveHour, $fiveHour, $this->fiveHourReset());
        $this->readWindow(UsageWindow::Weekly, $weekly, $this->weekResets);
    }

    private function readPool(float $own, float $other, float $fiveHour): void
    {
        $this->readWindow(UsageWindow::Weekly, $own, $this->weekResets);
        $this->readWindow(UsageWindow::FiveHour, $fiveHour, $this->fiveHourReset());
        $this->readings->record(new WindowReading($this->other(), UsageWindow::Weekly, new Usage($other, $this->weekResets)));
    }

    private function decidePooled(): StartDecision
    {
        return $this->guard()->decide($this->account(), 0);
    }

    private function other(): Account
    {
        return new Account(Provider::Codex, 'main');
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
        return new CeilingStartGuard($this->readings, $this->clock, $ceilings, new AccountsInMemory($this->account(), $this->other()));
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
