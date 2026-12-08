<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Budget\Domain;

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
use Intakt\Tests\Core\Budget\ReadingsUpdatedAfterTheFirstWeeklyRead;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

#[CoversClass(CeilingStartGuard::class)]
#[UsesClass(Account::class)]
#[UsesClass(AccountRoom::class)]
#[UsesClass(CurrentUses::class)]
#[UsesClass(WeekPace::class)]
#[UsesClass(StartDecision::class)]
#[UsesClass(Usage::class)]
#[UsesClass(UsageWindow::class)]
#[UsesClass(WindowReading::class)]
#[UsesClass(WindowUse::class)]
final class CeilingStartGuardConsistencyTest extends TestCase
{
    private const array CEILINGS = ['five-hour' => 90.0, 'weekly' => 90.0];

    private MockClock $clock;
    private ReadingsInMemory $readings;

    // Either reading alone refuses, because the hour-old 89% leaves the pace to the other account, far ahead, and the 95% is at the weekly ceiling.
    public function testAWeeklyReadingRecordedDuringADecisionDoesNotSplitItAcrossTwoReadings(): void
    {
        $week = $this->clock->now()->modify('+2 hours');
        $this->weekly($this->account(), new Usage(89.0, $week));
        $this->clock->sleep(3600);
        $this->fiveHour(new Usage(40.0, $this->clock->now()->modify('+3 hours')));
        $this->weekly($this->other(), new Usage(60.0, $this->clock->now()->modify('+6 days +23 hours')));
        $racing = new ReadingsUpdatedAfterTheFirstWeeklyRead($this->readings, new WindowReading($this->account(), UsageWindow::Weekly, new Usage(95.0, $week)));

        $decision = new CeilingStartGuard($racing, $this->clock, self::CEILINGS, $this->pool())->decide($this->account(), 0);

        self::assertSame([StartDecision::AtCeiling, 1], [$decision, $racing->weeklyReads]);
    }

    public function testARoomReadsTheAccountsOwnWeekOnce(): void
    {
        $week = $this->clock->now()->modify('+2 hours');
        $this->weekly($this->account(), new Usage(89.0, $week));
        $racing = new ReadingsUpdatedAfterTheFirstWeeklyRead($this->readings, new WindowReading($this->account(), UsageWindow::Weekly, new Usage(95.0, $week)));

        $room = new CeilingStartGuard($racing, $this->clock, self::CEILINGS, $this->pool())->roomOf($this->account());

        self::assertSame([null, 1], [$room->atCeiling, $racing->weeklyReads]);
    }

    public function testAHeldAccountIsNotReportedFreeWhileAnOldWeeklyReadingAtTheCeilingStillRefuses(): void
    {
        $weekResets = $this->clock->now()->modify('+6 days');
        $this->weekly($this->account(), new Usage(95.0, $weekResets));
        $this->clock->modify('+1 hour');
        $this->fiveHour(new Usage(95.0, $this->clock->now()->modify('+2 hours')));

        $room = $this->guard()->roomOf($this->account());

        self::assertEquals([UsageWindow::Weekly, $weekResets], [$room->atCeiling, $room->resetsAt]);
        $this->clock->modify('@'.($weekResets->getTimestamp() - 1));
        self::assertSame(StartDecision::AtCeiling, $this->guard()->decide($this->account(), 0));
        $this->clock->modify('@'.$weekResets->getTimestamp());
        self::assertSame(StartDecision::Start, $this->guard()->decide($this->account(), 0));
    }

    public function testAnOldWeeklyReadingAtTheCeilingAloneLeavesTheAccountEligible(): void
    {
        $this->weekly($this->account(), new Usage(95.0, $this->clock->now()->modify('+6 days')));
        $this->clock->modify('+1 hour');
        $this->fiveHour(new Usage(10.0, $this->clock->now()->modify('+2 hours')));

        $room = $this->guard()->roomOf($this->account());

        self::assertSame([null, false], [$room->atCeiling, $room->trusted]);
    }

    public function testAWindowWithoutResetTimeAtItsCeilingIsReportedFreeOnceItsLengthHasPassed(): void
    {
        $this->fiveHour(new Usage(95.0, null));

        $release = $this->guard()->roomOf($this->account())->resetsAt;

        $this->clock->sleep(UsageWindow::FiveHour->seconds() - 1);
        $before = $this->guard()->decide($this->account(), 0);
        $this->clock->sleep(1);
        self::assertEquals([$this->clock->now(), StartDecision::AtCeiling, StartDecision::Start], [$release, $before, $this->guard()->decide($this->account(), 0)]);
    }

    // The store's clock passes the next whole second while the decision runs, so an age it works out then is a second too old.
    public function testAParallelStartOnAReadingExactlyAtItsFreshLimitStartsWhileTheClockTicksDuringTheDecision(): void
    {
        $ticking = new ClockTickingAMillisecondPerRead($this->clock);
        $readings = new ReadingsInMemory($ticking);
        $readings->record(new WindowReading($this->account(), UsageWindow::FiveHour, new Usage(0.0, $this->clock->now()->modify('+3 hours'))));
        $readings->record(new WindowReading($this->account(), UsageWindow::Weekly, new Usage(0.0, $this->clock->now()->modify('+6 days'))));
        $this->clock->modify('+'.CeilingStartGuard::PARALLEL_TRUSTED_FOR_SECONDS.' seconds +995 milliseconds');

        $decision = new CeilingStartGuard($readings, $ticking, self::CEILINGS, $this->pool())->decide($this->account(), 1);

        self::assertSame(StartDecision::Start, $decision);
    }

    public function testAParallelStartOnAReadingOneSecondPastItsFreshLimitIsRefused(): void
    {
        $this->fiveHour(new Usage(0.0, $this->clock->now()->modify('+3 hours')));
        $this->weekly($this->account(), new Usage(0.0, $this->clock->now()->modify('+6 days')));
        $this->clock->sleep(CeilingStartGuard::PARALLEL_TRUSTED_FOR_SECONDS + 1);

        self::assertSame(StartDecision::ReadingNotFreshEnough, $this->guard()->decide($this->account(), 1));
    }

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-11-02 08:00:00 UTC');
        $this->readings = new ReadingsInMemory($this->clock);
    }

    private function account(): Account
    {
        return new Account(Provider::ClaudeCode, 'main');
    }

    private function weekly(Account $account, Usage $usage): void
    {
        $this->readings->record(new WindowReading($account, UsageWindow::Weekly, $usage));
    }

    private function fiveHour(Usage $usage): void
    {
        $this->readings->record(new WindowReading($this->account(), UsageWindow::FiveHour, $usage));
    }

    private function other(): Account
    {
        return new Account(Provider::Codex, 'main');
    }

    private function pool(): AccountsInMemory
    {
        return new AccountsInMemory($this->account(), $this->other());
    }

    private function guard(): CeilingStartGuard
    {
        return new CeilingStartGuard($this->readings, $this->clock, self::CEILINGS, $this->pool());
    }
}
