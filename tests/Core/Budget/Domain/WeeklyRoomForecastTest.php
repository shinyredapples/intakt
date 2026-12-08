<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Budget\Domain;

use DateTimeImmutable;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Budget\Contract\ReadingOutcome;
use Intakt\Core\Budget\Contract\Usage;
use Intakt\Core\Budget\Contract\UsageWindow;
use Intakt\Core\Budget\Contract\WindowReading;
use Intakt\Core\Budget\Contract\WindowUse;
use Intakt\Core\Budget\Domain\CeilingStartGuard;
use Intakt\Core\Budget\Domain\WeeklyRoomForecast;
use Intakt\Tests\Core\Budget\ReadingsInMemory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

#[CoversClass(WeeklyRoomForecast::class)]
#[UsesClass(Account::class)]
#[UsesClass(CeilingStartGuard::class)]
#[UsesClass(Usage::class)]
#[UsesClass(UsageWindow::class)]
#[UsesClass(WindowReading::class)]
#[UsesClass(WindowUse::class)]
final class WeeklyRoomForecastTest extends TestCase
{
    private MockClock $clock;
    private ReadingsInMemory $readings;

    // 50 is left, because 10 points in 12 hours, then 36 hours to the reset at the same rate, use 20 + 30 = 50.
    public function testTheWeekIsProjectedToItsResetAtTheRateMeasuredSinceItsFirstReading(): void
    {
        $this->readAndWait(10.0, 6 * 3600);
        $this->readAndWait(15.0, 6 * 3600);
        $this->readAndWait(20.0, 600);

        self::assertEqualsWithDelta(50.0, $this->roomAtReset(), 1e-9);
    }

    public function testAnAccountWithOneWeeklyReadingHasNoMeasuredRate(): void
    {
        $this->readAndWait(10.0, 600);

        self::assertNull($this->roomAtReset());
    }

    public function testAnAccountWithoutAWeeklyReadingHasNoForecast(): void
    {
        self::assertNull($this->roomAtReset());
    }

    public function testTwoReadingsTakenInOneMomentGiveNoMeasuredRate(): void
    {
        $this->readAndWait(10.0, 0);
        $this->readAndWait(20.0, 600);

        self::assertNull($this->roomAtReset());
    }

    public function testALatestReadingOlderThanItIsTrustedForGivesNoForecast(): void
    {
        $this->readAndWait(10.0, 12 * 3600);
        $this->readAndWait(20.0, CeilingStartGuard::TRUSTED_FOR_SECONDS + 1);

        self::assertNull($this->roomAtReset());
    }

    public function testALatestReadingExactlyAsOldAsItIsTrustedForStillGivesAForecast(): void
    {
        $this->readAndWait(10.0, 12 * 3600);
        $this->readAndWait(20.0, CeilingStartGuard::TRUSTED_FOR_SECONDS);

        self::assertEqualsWithDelta(50.0, $this->roomAtReset(), 1e-9);
    }

    public function testALatestReadingWithoutAResetTimeGivesNoForecast(): void
    {
        $this->readAndWait(10.0, 12 * 3600);
        $this->readWithReset(20.0, null);

        self::assertNull($this->roomAtReset());
    }

    public function testALatestReadingWhoseResetIsNowGivesNoForecast(): void
    {
        $this->readAndWait(10.0, 12 * 3600);
        $this->readWithReset(20.0, new DateTimeImmutable('2026-11-01T12:10:00Z'));
        $this->clock->sleep(600);

        self::assertNull($this->roomAtReset());
    }

    public function testAFirstReadingOfAnEarlierWeekGivesNoMeasuredRate(): void
    {
        $this->readWithReset(10.0, new DateTimeImmutable('2026-11-01T06:00:00Z'));
        $this->clock->sleep(12 * 3600);
        $this->readAndWait(20.0, 600);

        self::assertNull($this->roomAtReset());
    }

    public function testAFirstReadingWhoseResetPassedBeforeTheLatestWasTakenGivesNoMeasuredRate(): void
    {
        $this->readWithReset(10.0, new DateTimeImmutable('2026-11-01T00:20:00Z'));
        $this->clock->sleep(1800);
        $this->readWithReset(15.0, new DateTimeImmutable('2026-11-01T01:10:00Z'));

        self::assertNull($this->roomAtReset());
    }

    public function testAFirstReadingWhoseResetIsStillAheadOfTheLatestMeasuresTheRate(): void
    {
        $this->readWithReset(10.0, new DateTimeImmutable('2026-11-01T01:00:00Z'));
        $this->clock->sleep(1800);
        $this->readWithReset(15.0, new DateTimeImmutable('2026-11-01T01:10:00Z'));

        self::assertEqualsWithDelta(85.0 - 5.0 / 1800 * 2400, $this->roomAtReset(), 1e-9);
    }

    public function testALatestReadingBelowTheWeeksFirstGivesNoForecast(): void
    {
        $this->readAndWait(20.0, 12 * 3600);
        $this->readAndWait(10.0, 600);

        self::assertNull($this->roomAtReset());
    }

    public function testAnAccountWhoseUseDidNotGrowKeepsWhatItHasNotUsed(): void
    {
        $this->readAndWait(30.0, 12 * 3600);
        $this->readAndWait(30.0, 600);

        self::assertEqualsWithDelta(70.0, $this->roomAtReset(), 1e-9);
    }

    public function testAWeekProjectedPastItsWholeAllowanceLeavesNoRoom(): void
    {
        $this->readAndWait(10.0, 12 * 3600);
        $this->readAndWait(40.0, 600);

        self::assertSame(0.0, $this->roomAtReset());
    }

    public function testAnotherAccountsReadingsNeverFeedTheForecast(): void
    {
        self::assertSame(ReadingOutcome::Recorded, $this->readings->record(new WindowReading(new Account(Provider::ClaudeCode, 'second'), UsageWindow::Weekly, new Usage(5.0, $this->weekResets()))));
        $this->clock->sleep(12 * 3600);
        $this->readAndWait(20.0, 600);

        self::assertNull($this->roomAtReset());
    }

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-11-01 00:00:00 UTC');
        $this->readings = new ReadingsInMemory($this->clock);
    }

    private function readAndWait(float $usedPercent, int $seconds): void
    {
        $this->readWithReset($usedPercent, $this->weekResets());
        $this->clock->sleep($seconds);
    }

    private function weekResets(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-11-03T00:00:00Z');
    }

    private function readWithReset(float $usedPercent, ?DateTimeImmutable $resetsAt): void
    {
        self::assertSame(ReadingOutcome::Recorded, $this->readings->record(new WindowReading($this->main(), UsageWindow::Weekly, new Usage($usedPercent, $resetsAt))));
    }

    private function roomAtReset(): ?float
    {
        return new WeeklyRoomForecast($this->readings, $this->clock)->roomAtResetOf($this->main());
    }

    private function main(): Account
    {
        return new Account(Provider::ClaudeCode, 'main');
    }
}
