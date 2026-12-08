<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Budget\Domain;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Budget\Contract\ReadingOutcome;
use Intakt\Core\Budget\Contract\Usage;
use Intakt\Core\Budget\Contract\UsageWindow;
use Intakt\Core\Budget\Contract\WindowReading;
use Intakt\Core\Budget\Contract\WindowUse;
use Intakt\Core\Budget\Domain\CeilingStartGuard;
use Intakt\Core\Budget\Domain\WeeklyRoomForecast;
use Intakt\Core\Budget\Domain\WindowReadingRecord;
use Intakt\Core\Budget\Infrastructure\AccountReadingLock;
use Intakt\Core\Budget\Infrastructure\DoctrineMeasuredUse;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

// The readings go through the install's database, so the forecast reads what the store kept after its cleanup, not what a test double holds.
#[Group('persistence')]
#[CoversClass(WeeklyRoomForecast::class)]
#[UsesClass(DoctrineMeasuredUse::class)]
#[UsesClass(AccountReadingLock::class)]
#[UsesClass(WindowReadingRecord::class)]
#[UsesClass(CeilingStartGuard::class)]
#[UsesClass(Account::class)]
#[UsesClass(Usage::class)]
#[UsesClass(UsageWindow::class)]
#[UsesClass(WindowReading::class)]
#[UsesClass(WindowUse::class)]
#[UsesClass(ReadingOutcome::class)]
final class WeeklyRoomForecastOnStoredReadingsTest extends KernelTestCase
{
    private MockClock $clock;
    private DoctrineMeasuredUse $measured;

    // 50 is left, because 10 points in 12 hours, then 36 hours to the reset at the same rate, use 20 + 30 = 50; the reading between changes nothing, because the store drops it.
    public function testStoredReadingsProjectTheWeekToItsResetAtTheMeasuredRate(): void
    {
        $this->readAndWait($this->claude('main'), 10.0, 6 * 3600);
        $this->readAndWait($this->claude('main'), 15.0, 6 * 3600);
        $this->readAndWait($this->claude('main'), 20.0, 600);

        self::assertEqualsWithDelta(50.0, $this->roomAtResetOf($this->claude('main')), 1e-9);
    }

    public function testAnAccountWithOneStoredWeeklyReadingHasNoForecast(): void
    {
        $this->readAndWait($this->claude('main'), 10.0, 12 * 3600);
        $this->readAndWait($this->claude('main'), 20.0, 600);
        $this->readAndWait($this->claude('second'), 30.0, 600);

        self::assertNull($this->roomAtResetOf($this->claude('second')));
    }

    // 60 is left, because 10 points in two days from the 5 the reading without a reset left stored, then five days to the reset at the same rate, use 15 + 25 = 40.
    public function testAReadingWithoutAResetLeavesTheWeeksRateToTheNextReading(): void
    {
        $this->readWithReset(5.0, new DateTimeImmutable('2026-11-08T00:00:00Z'), 86400);
        $this->readWithReset(10.0, null, 0);
        self::assertNull($this->roomAtResetOf($this->claude('main')));
        $this->clock->sleep(86400);

        $this->readWithReset(15.0, new DateTimeImmutable('2026-11-08T00:00:00Z'), 0);

        self::assertEqualsWithDelta(60.0, $this->roomAtResetOf($this->claude('main')), 1e-9);
    }

    public function testAReadingWhoseResetHadPassedGivesNoRateToAWeekResettingCloseAfterIt(): void
    {
        $this->readWithReset(10.0, new DateTimeImmutable('2026-11-01T00:20:00Z'), 1800);

        $this->readWithReset(15.0, new DateTimeImmutable('2026-11-01T01:10:00Z'), 0);

        self::assertNull($this->roomAtResetOf($this->claude('main')));
    }

    protected function setUp(): void
    {
        $entities = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entities);
        EmptyDatabase::rowsIn(self::getContainer());
        $this->clock = new MockClock('2026-11-01 00:00:00 UTC');
        $this->measured = new DoctrineMeasuredUse($entities, $this->clock, new EventDispatcher(), new AccountReadingLock(new LockFactory(new InMemoryStore())));
    }

    private function claude(string $name): Account
    {
        return new Account(Provider::ClaudeCode, $name);
    }

    private function readAndWait(Account $account, float $usedPercent, int $seconds): void
    {
        self::assertSame(ReadingOutcome::Recorded, $this->measured->record(new WindowReading($account, UsageWindow::Weekly, new Usage($usedPercent, new DateTimeImmutable('2026-11-03T00:00:00Z')))));
        $this->clock->sleep($seconds);
    }

    private function readWithReset(float $usedPercent, ?DateTimeImmutable $resetsAt, int $seconds): void
    {
        self::assertSame(ReadingOutcome::Recorded, $this->measured->record(new WindowReading($this->claude('main'), UsageWindow::Weekly, new Usage($usedPercent, $resetsAt))));
        $this->clock->sleep($seconds);
    }

    private function roomAtResetOf(Account $account): ?float
    {
        return new WeeklyRoomForecast($this->measured, $this->clock)->roomAtResetOf($account);
    }
}
