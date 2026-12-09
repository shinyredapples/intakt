<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Budget\Domain;

use DateTimeImmutable;
use DateTimeZone;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Budget\Contract\StartDecision;
use Intakt\Core\Budget\Contract\Usage;
use Intakt\Core\Budget\Contract\UsageWindow;
use Intakt\Core\Budget\Contract\WindowReading;
use Intakt\Core\Budget\Contract\WindowUse;
use Intakt\Core\Budget\Domain\AccountRoom;
use Intakt\Core\Budget\Domain\CeilingStartGuard;
use Intakt\Tests\Core\Budget\ReadingsInMemory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\DatePoint;
use Symfony\Component\Clock\MockClock;

#[CoversClass(CeilingStartGuard::class)]
#[CoversClass(StartDecision::class)]
#[UsesClass(Account::class)]
#[UsesClass(AccountRoom::class)]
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

    public function testTheWeeklyCeilingSuppliesTheCauseAndItsResetWhenTheShortResetIsInferred(): void
    {
        $ceilings = ['five-hour' => 60.0, 'weekly' => 70.0];
        $this->readWindow(UsageWindow::Weekly, 75.0, $this->clock->now()->modify('+1 day'));
        $this->readWindow(UsageWindow::FiveHour, 65.0, null);

        $room = $this->guard($ceilings)->roomOf($this->account());

        self::assertSame([UsageWindow::Weekly, 86400], [$room->atCeiling, $this->secondsUntil($room->resetsAt)]);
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
        $decision = (new CeilingStartGuard($this->readings, $clock, ['five-hour' => 90.0, 'weekly' => 90.0]))->decide($this->account(), 1);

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

        $room = (new CeilingStartGuard($this->readings, $moving, ['five-hour' => 90.0, 'weekly' => 90.0]))->roomOf($this->account());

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

    public function testOnlyAStartDecisionAdmits(): void
    {
        $admitting = array_filter(StartDecision::cases(), static fn (StartDecision $decision): bool => $decision->admits());

        self::assertSame([StartDecision::Start], array_values($admitting));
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
        return new CeilingStartGuard($this->readings, $this->clock, $ceilings);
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
