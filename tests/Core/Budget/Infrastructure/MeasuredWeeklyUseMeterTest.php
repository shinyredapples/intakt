<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Budget\Infrastructure;

use DateTimeImmutable;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Budget\Contract\Usage;
use Intakt\Core\Budget\Contract\UsageWindow;
use Intakt\Core\Budget\Contract\WeeklyUseStart;
use Intakt\Core\Budget\Contract\WindowReading;
use Intakt\Core\Budget\Contract\WindowUse;
use Intakt\Core\Budget\Infrastructure\MeasuredWeeklyUseMeter;
use Intakt\Tests\Core\Budget\ReadingsInMemory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

#[CoversClass(MeasuredWeeklyUseMeter::class)]
#[CoversClass(WeeklyUseStart::class)]
#[UsesClass(WindowUse::class)]
#[UsesClass(Usage::class)]
#[UsesClass(WindowReading::class)]
#[UsesClass(Account::class)]
final class MeasuredWeeklyUseMeterTest extends TestCase
{
    private const string RESET = '2026-12-12 09:00:00 UTC';

    private MockClock $clock;

    private ReadingsInMemory $readings;

    private MeasuredWeeklyUseMeter $meter;

    public function testTheShareIsTheUsedFractionAtTheEndMinusTheOneAtTheStart(): void
    {
        $this->read(20.0);
        $start = $this->startOf('main');
        $this->clock->sleep(600);
        $this->read(24.0);

        self::assertSame(0.04, $this->meter->shareSince($start));
    }

    public function testTheShareReadsOnlyTheWeeklyWindowOfTheAccountItStartedOn(): void
    {
        $this->read(20.0);
        $start = $this->startOf('main');
        $this->clock->sleep(600);
        $this->read(24.0);
        $this->store('spare', UsageWindow::Weekly, new Usage(70.0, $this->moment(self::RESET)));
        $this->store('main', UsageWindow::FiveHour, new Usage(80.0, $this->moment('2026-12-08 12:00:00 UTC')));

        self::assertSame(0.04, $this->meter->shareSince($start));
    }

    public function testANewerReadingWithUnchangedUseIsAMeasuredZero(): void
    {
        $this->read(20.0);
        $start = $this->startOf('main');
        $this->clock->sleep(600);
        $this->read(20.0);

        self::assertSame(0.0, $this->meter->shareSince($start));
    }

    public function testAnAccountWithoutAReadingHasNoStart(): void
    {
        $this->store('spare', UsageWindow::Weekly, new Usage(20.0, $this->moment(self::RESET)));

        self::assertNull($this->meter->startOf($this->account('main')));
    }

    public function testAReadingNotRenewedSinceTheStartGivesNoShareRatherThanZero(): void
    {
        $this->read(20.0);
        $start = $this->startOf('main');
        $this->clock->sleep(600);

        self::assertNull($this->meter->shareSince($start));
    }

    public function testAReadingOfTheStartsOwnSecondGivesNoShareAndOneOfTheNextSecondDoes(): void
    {
        $this->read(20.0);
        $start = $this->startOf('main');
        $this->clock->sleep(0.5);
        $this->read(24.0);
        self::assertNull($this->meter->shareSince($start));

        $this->clock->sleep(0.5);
        $this->read(24.0);

        self::assertSame(0.04, $this->meter->shareSince($start));
    }

    public function testAStartReadingCountsForThirtyMinutesAndNotASecondLonger(): void
    {
        $this->read(20.0);
        $this->clock->sleep(1800);
        self::assertInstanceOf(WeeklyUseStart::class, $this->meter->startOf($this->account('main')));

        $this->clock->sleep(1);

        self::assertNull($this->meter->startOf($this->account('main')));
    }

    public function testAnEndReadingCountsForThirtyMinutesAndNotASecondLonger(): void
    {
        $this->read(20.0);
        $start = $this->startOf('main');
        $this->clock->sleep(60);
        $this->read(24.0);
        $this->clock->sleep(1800);
        self::assertSame(0.04, $this->meter->shareSince($start));

        $this->clock->sleep(1);

        self::assertNull($this->meter->shareSince($start));
    }

    // Also when the new week already climbed past the start, because the difference would then look like a share.
    #[TestWith([3.0], 'below the start')]
    #[TestWith([24.0], 'past the start')]
    public function testAResetInsideTheBuildGivesNoShare(float $usedInTheNewWeek): void
    {
        $this->read(20.0, '2026-12-08 10:05:00 UTC');
        $start = $this->startOf('main');
        $this->clock->sleep(600);
        $this->read($usedInTheNewWeek, '2026-12-15 10:05:00 UTC');

        self::assertNull($this->meter->shareSince($start));
    }

    public function testAStartWhoseResetPassedGivesNoShareEvenWhenTheEndNamesAResetWithinTheHour(): void
    {
        $this->read(20.0, '2026-12-08 10:05:00 UTC');
        $start = $this->startOf('main');
        $this->clock->sleep(600);
        $this->read(24.0, '2026-12-08 10:35:00 UTC');

        self::assertNull($this->meter->shareSince($start));
    }

    public function testAnEndReadingWhoseResetHasComeGivesNoShareAndASecondBeforeItDoes(): void
    {
        $this->read(20.0, '2026-12-08 10:20:00 UTC');
        $start = $this->startOf('main');
        $this->clock->sleep(60);
        $this->read(24.0, '2026-12-08 10:10:00 UTC');
        $this->clock->sleep(539);
        self::assertSame(0.04, $this->meter->shareSince($start));

        $this->clock->sleep(1);

        self::assertNull($this->meter->shareSince($start));
    }

    #[TestWith(['2026-12-12 10:00:00 UTC', 0.04], 'an hour later')]
    #[TestWith(['2026-12-12 10:00:01 UTC', null], 'a second more than an hour later')]
    #[TestWith(['2026-12-12 08:00:00 UTC', 0.04], 'an hour earlier')]
    #[TestWith(['2026-12-12 07:59:59 UTC', null], 'a second more than an hour earlier')]
    public function testResetsAnHourApartAreOneWeekAndFurtherApartGiveNoShare(string $resetAtTheEnd, ?float $share): void
    {
        $this->read(20.0);
        $start = $this->startOf('main');
        $this->clock->sleep(600);
        $this->read(24.0, $resetAtTheEnd);

        self::assertSame($share, $this->meter->shareSince($start));
    }

    #[TestWith([null, self::RESET], 'at the start')]
    #[TestWith([self::RESET, null], 'at the end')]
    #[TestWith([null, null], 'at both')]
    public function testAReadingWithoutAResetGivesNoShare(?string $atTheStart, ?string $atTheEnd): void
    {
        $this->read(20.0, $atTheStart);
        $start = $this->startOf('main');
        $this->clock->sleep(600);
        $this->read(24.0, $atTheEnd);

        self::assertNull($this->meter->shareSince($start));
    }

    public function testUseThatFellWithinTheWeekGivesNoShare(): void
    {
        $this->read(20.0);
        $start = $this->startOf('main');
        $this->clock->sleep(600);
        $this->read(19.9);

        self::assertNull($this->meter->shareSince($start));
    }

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-12-08 10:00:00 UTC');
        $this->readings = new ReadingsInMemory($this->clock);
        $this->meter = new MeasuredWeeklyUseMeter($this->readings, $this->clock);
    }

    private function read(float $usedPercent, ?string $reset = self::RESET): void
    {
        $this->store('main', UsageWindow::Weekly, new Usage($usedPercent, null === $reset ? null : $this->moment($reset)));
    }

    private function moment(string $moment): DateTimeImmutable
    {
        return new MockClock($moment)->now();
    }

    private function store(string $account, UsageWindow $window, Usage $usage): void
    {
        $this->readings->record(new WindowReading($this->account($account), $window, $usage));
    }

    private function account(string $name): Account
    {
        return new Account(Provider::ClaudeCode, $name);
    }

    private function startOf(string $account): WeeklyUseStart
    {
        $start = $this->meter->startOf($this->account($account));
        self::assertInstanceOf(WeeklyUseStart::class, $start);

        return $start;
    }
}
