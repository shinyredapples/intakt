<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Budget\Domain;

use DateTimeImmutable;
use DateTimeZone;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Budget\Contract\Usage;
use Intakt\Core\Budget\Contract\UsageWindow;
use Intakt\Core\Budget\Contract\WindowReading;
use Intakt\Core\Budget\Domain\WeeklyRoomForecast;
use Intakt\Core\Budget\Domain\WindowReadingRecord;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(WeeklyRoomForecast::class)]
#[UsesClass(WindowReadingRecord::class)]
#[UsesClass(WindowReading::class)]
#[UsesClass(Usage::class)]
#[UsesClass(Account::class)]
final class WeeklyRoomForecastTest extends TestCase
{
    public function testARisingRateIsProjectedFromTheLatestReadingToItsReset(): void
    {
        $forecast = $this->forecast($this->read(10.0, '08:00'), $this->read(20.0, '09:00'));

        self::assertSame(0.65, $forecast->roomAt($this->at('09:00')));
    }

    public function testAFlatRateLeavesTheUnusedPartOfTheWeek(): void
    {
        $forecast = $this->forecast($this->read(30.0, '08:00'), $this->read(30.0, '09:00'));

        self::assertSame(0.7, $forecast->roomAt($this->at('09:00')));
    }

    public function testAWeekProjectedToRunOutBeforeItsResetHasNoRoomLeft(): void
    {
        $forecast = $this->forecast($this->read(10.0, '08:00'), $this->read(80.0, '09:00'));

        self::assertSame(0.0, $forecast->roomAt($this->at('09:00')));
    }

    public function testTheWeeksFirstReadingIsTheBaselineNotAMiddleOne(): void
    {
        $forecast = $this->forecast($this->read(10.0, '08:00'), $this->read(18.0, '08:30'), $this->read(20.0, '09:00'));

        self::assertSame(0.65, $forecast->roomAt($this->at('09:00')));
    }

    public function testAnAccountWithoutReadingsHasUnknownRoom(): void
    {
        self::assertNull($this->forecast()->roomAt($this->at('09:00')));
    }

    public function testASingleReadingHasUnknownRoom(): void
    {
        self::assertNull($this->forecast($this->read(20.0, '09:00'))->roomAt($this->at('09:00')));
    }

    public function testALatestReadingExactlyThirtyMinutesOldIsStillTrusted(): void
    {
        $forecast = $this->forecast($this->read(10.0, '08:00'), $this->read(20.0, '09:00'));

        self::assertSame(0.65, $forecast->roomAt($this->at('09:30')));
    }

    public function testALatestReadingOlderThanThirtyMinutesHasUnknownRoom(): void
    {
        $forecast = $this->forecast($this->read(10.0, '08:00'), $this->read(20.0, '09:00'));

        self::assertNull($forecast->roomAt($this->at('09:30:01')));
    }

    public function testALatestReadingWithoutAResetHasUnknownRoom(): void
    {
        $forecast = $this->forecast($this->read(10.0, '08:00'), $this->record(20.0, '09:00', null));

        self::assertNull($forecast->roomAt($this->at('09:00')));
    }

    public function testALatestReadingWhoseResetHasComeHasUnknownRoom(): void
    {
        $forecast = $this->forecast($this->record(10.0, '08:00', '09:10:00'), $this->record(20.0, '09:00', '09:10:00'));

        self::assertNull($forecast->roomAt($this->at('09:10')));
    }

    public function testABaselineWithoutAResetHasUnknownRoom(): void
    {
        $forecast = $this->forecast($this->record(10.0, '08:00', null), $this->read(20.0, '09:00'));

        self::assertNull($forecast->roomAt($this->at('09:00')));
    }

    public function testABaselineWhoseResetPassedBeforeTheLatestReadingHasUnknownRoom(): void
    {
        $forecast = $this->forecast($this->record(10.0, '08:00', '08:30:00'), $this->record(20.0, '09:00', '09:15:00'));

        self::assertNull($forecast->roomAt($this->at('09:00')));
    }

    public function testTwoReadingsTakenAtTheSameMomentHaveUnknownRoom(): void
    {
        $forecast = $this->forecast($this->read(10.0, '09:00'), $this->read(20.0, '09:00'));

        self::assertNull($forecast->roomAt($this->at('09:00')));
    }

    public function testTwoReadingsWithinTheSameSecondHaveUnknownRoom(): void
    {
        $forecast = $this->forecast($this->read(10.0, '09:00:00.1'), $this->read(20.0, '09:00:00.9'));

        self::assertNull($forecast->roomAt($this->at('09:00')));
    }

    public function testAResetExactlyOneHourFromTheBaselinesIsTheSameWeek(): void
    {
        $forecast = $this->forecast($this->record(10.0, '08:00', '09:30:00'), $this->read(20.0, '09:00'));

        self::assertSame(0.65, $forecast->roomAt($this->at('09:00')));
    }

    public function testAResetMoreThanOneHourFromTheBaselinesHasUnknownRoom(): void
    {
        $forecast = $this->forecast($this->record(10.0, '08:00', '09:29:59'), $this->read(20.0, '09:00'));

        self::assertNull($forecast->roomAt($this->at('09:00')));
    }

    public function testFallingUseHasUnknownRoom(): void
    {
        $forecast = $this->forecast($this->read(20.0, '08:00'), $this->read(10.0, '09:00'));

        self::assertNull($forecast->roomAt($this->at('09:00')));
    }

    private function read(float $usedPercent, string $time): WindowReadingRecord
    {
        return $this->record($usedPercent, $time, '10:30:00');
    }

    private function record(float $usedPercent, string $time, ?string $resetTime): WindowReadingRecord
    {
        $resetsAt = null === $resetTime ? null : $this->at($resetTime);
        $reading = new WindowReading(new Account(Provider::ClaudeCode, 'main'), UsageWindow::Weekly, new Usage($usedPercent, $resetsAt));

        return new WindowReadingRecord($reading, $this->at($time));
    }

    private function forecast(WindowReadingRecord ...$readings): WeeklyRoomForecast
    {
        return new WeeklyRoomForecast(array_values($readings));
    }

    private function at(string $time): DateTimeImmutable
    {
        $moment = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s.u', '2026-11-01 '.str_pad(explode('.', $time)[0], 8, ':00').'.'.(explode('.', $time)[1] ?? '0'), new DateTimeZone('UTC'));
        self::assertInstanceOf(DateTimeImmutable::class, $moment);

        return $moment;
    }
}
