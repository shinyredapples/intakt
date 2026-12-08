<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Budget\Infrastructure;

use DateTimeImmutable;
use Doctrine\Common\EventManager;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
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
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

#[Group('persistence')]
#[CoversClass(DoctrineMeasuredUse::class)]
#[UsesClass(AccountReadingLock::class)]
#[CoversClass(WindowReadingRecord::class)]
#[CoversClass(WindowUse::class)]
#[CoversClass(UsageWindow::class)]
#[CoversClass(ReadingOutcome::class)]
#[UsesClass(WindowReading::class)]
#[UsesClass(Usage::class)]
#[UsesClass(Account::class)]
#[UsesClass(WeeklyRoomForecast::class)]
#[UsesClass(CeilingStartGuard::class)]
final class DoctrineMeasuredUseTest extends KernelTestCase
{
    private EntityManagerInterface $entities;
    private MockClock $clock;
    private DoctrineMeasuredUse $measured;

    public function testAReadingIsKeptWithItsResetTimeAndItsAgeOnTheClock(): void
    {
        $this->record($this->reading($this->claude('main'), UsageWindow::FiveHour, 42.0));

        $this->clock->sleep(90);
        $use = $this->measured->of($this->claude('main'), UsageWindow::FiveHour);

        self::assertNotNull($use);
        self::assertSame(42.0, $use->usage->usedPercent);
        self::assertEquals(new DateTimeImmutable('2026-11-01T10:00:00Z'), $use->usage->resetsAt);
        self::assertEquals(new DateTimeImmutable('2026-11-01T08:00:00Z'), $use->takenAt);
        self::assertSame(90, $use->ageInSeconds);
    }

    public function testAWindowWithoutAReadingHasNoMeasuredUse(): void
    {
        self::assertNull($this->measured->of($this->claude('main'), UsageWindow::Weekly));
    }

    public function testANewerReadingOfAWindowReplacesTheOlderOne(): void
    {
        $this->record($this->reading($this->claude('main'), UsageWindow::FiveHour, 42.0));
        $this->clock->sleep(600);

        $this->record($this->reading($this->claude('main'), UsageWindow::FiveHour, 55.5));

        $use = $this->measured->of($this->claude('main'), UsageWindow::FiveHour);
        self::assertSame(55.5, $use?->usage->usedPercent);
        self::assertSame(0, $use->ageInSeconds);
    }

    public function testTwoReadingsWithinOneSecondKeepTheOneRecordedLast(): void
    {
        $this->record($this->reading($this->claude('main'), UsageWindow::FiveHour, 42.0));

        $this->record($this->reading($this->claude('main'), UsageWindow::FiveHour, 43.0));

        self::assertSame(43.0, $this->measured->of($this->claude('main'), UsageWindow::FiveHour)?->usage->usedPercent);
    }

    public function testAReadingOfOneWindowLeavesTheOtherWindowOfTheAccountAlone(): void
    {
        $this->record($this->reading($this->claude('main'), UsageWindow::Weekly, 30.0));

        $this->record($this->reading($this->claude('main'), UsageWindow::FiveHour, 80.0));

        self::assertSame(30.0, $this->measured->of($this->claude('main'), UsageWindow::Weekly)?->usage->usedPercent);
    }

    public function testAReadingIsNeverAppliedToAnotherAccountOfTheSameProvider(): void
    {
        $this->record($this->reading($this->claude('main'), UsageWindow::FiveHour, 95.0));

        self::assertNull($this->measured->of($this->claude('second'), UsageWindow::FiveHour));
    }

    public function testAReadingIsNeverAppliedToTheSameAccountNameOfAnotherProvider(): void
    {
        $this->record($this->reading($this->claude('main'), UsageWindow::FiveHour, 95.0));

        self::assertNull($this->measured->of(new Account(Provider::OpenAi, 'main'), UsageWindow::FiveHour));
    }

    public function testAReadingOfAnotherAccountLeavesAnAccountsOwnReadingAsItWas(): void
    {
        $this->record($this->reading($this->claude('main'), UsageWindow::FiveHour, 10.0));

        $this->record($this->reading($this->claude('second'), UsageWindow::FiveHour, 99.0));

        self::assertSame(10.0, $this->measured->of($this->claude('main'), UsageWindow::FiveHour)?->usage->usedPercent);
        self::assertSame(99.0, $this->measured->of($this->claude('second'), UsageWindow::FiveHour)?->usage->usedPercent);
    }

    public function testAReadingWhoseResetHasAlreadyPassedIsRefusedAndTheLastGoodOneStays(): void
    {
        $this->record($this->reading($this->claude('main'), UsageWindow::FiveHour, 20.0));

        $outcome = $this->measured->record(new WindowReading($this->claude('main'), UsageWindow::FiveHour, new Usage(100.0, new DateTimeImmutable('2026-11-01T07:59:59Z'))));

        self::assertSame(ReadingOutcome::ResetAlreadyPassed, $outcome);
        self::assertSame(20.0, $this->measured->of($this->claude('main'), UsageWindow::FiveHour)?->usage->usedPercent);
    }

    public function testAReadingThatResetsAtThisVeryMomentIsRefused(): void
    {
        $outcome = $this->measured->record(new WindowReading($this->claude('main'), UsageWindow::FiveHour, new Usage(100.0, new DateTimeImmutable('2026-11-01T08:00:00Z'))));

        self::assertSame(ReadingOutcome::ResetAlreadyPassed, $outcome);
        self::assertNull($this->measured->of($this->claude('main'), UsageWindow::FiveHour));
    }

    public function testAReadingWhoseResetIsFurtherAheadThanItsWindowIsLongIsRefused(): void
    {
        $outcome = $this->measured->record(new WindowReading($this->claude('main'), UsageWindow::FiveHour, new Usage(10.0, new DateTimeImmutable('2026-11-01T13:00:01Z'))));

        self::assertSame(ReadingOutcome::ResetBeyondWindow, $outcome);
        self::assertNull($this->measured->of($this->claude('main'), UsageWindow::FiveHour));
    }

    public function testAReadingThatResetsExactlyOneWindowLengthAheadIsKept(): void
    {
        $outcome = $this->measured->record(new WindowReading($this->claude('main'), UsageWindow::Weekly, new Usage(10.0, new DateTimeImmutable('2026-11-08T08:00:00Z'))));

        self::assertSame(ReadingOutcome::Recorded, $outcome);
        self::assertSame(10.0, $this->measured->of($this->claude('main'), UsageWindow::Weekly)?->usage->usedPercent);
    }

    public function testAReadingWithoutAResetTimeIsKeptWithoutOne(): void
    {
        $outcome = $this->measured->record(new WindowReading($this->claude('main'), UsageWindow::Weekly, new Usage(12.0, null)));

        self::assertSame(ReadingOutcome::Recorded, $outcome);
        self::assertNull($this->measured->of($this->claude('main'), UsageWindow::Weekly)?->usage->resetsAt);
    }

    public function testOnlyTheLatestReadingOfAWindowStaysStored(): void
    {
        foreach ([10.0, 20.0, 30.0] as $percent) {
            $this->record($this->reading($this->claude('main'), UsageWindow::FiveHour, $percent));
        }
        $this->record($this->reading($this->claude('second'), UsageWindow::FiveHour, 5.0));

        self::assertSame(2, $this->entities->getRepository(WindowReadingRecord::class)->count());
    }

    public function testTheWeeksFirstReadingStaysStoredBesideTheLatest(): void
    {
        foreach ([10.0, 20.0, 30.0] as $percent) {
            $this->record($this->reading($this->claude('main'), UsageWindow::Weekly, $percent));
            $this->clock->sleep(600);
        }

        self::assertSame([10.0, 30.0], $this->weeklyPercentsOf($this->claude('main')));
        self::assertSame(30.0, $this->measured->of($this->claude('main'), UsageWindow::Weekly)?->usage->usedPercent);
    }

    public function testWeeklyReadingsCarryTheirAgeOnTheClockOldestFirst(): void
    {
        $this->record($this->reading($this->claude('main'), UsageWindow::Weekly, 10.0));
        $this->clock->sleep(600);
        $this->record($this->reading($this->claude('main'), UsageWindow::Weekly, 20.0));
        $this->clock->sleep(60);

        self::assertSame([660, 60], array_map(static fn (WindowUse $use): int => $use->ageInSeconds, $this->measured->weeklyReadingsOf($this->claude('main'))));
    }

    public function testTheFirstReadingOfANewWeekDropsThePreviousWeeksReadings(): void
    {
        $this->record($this->reading($this->claude('main'), UsageWindow::Weekly, 10.0));
        $this->clock->sleep(600);
        $this->record($this->reading($this->claude('main'), UsageWindow::Weekly, 20.0));
        $this->clock->modify('2026-11-05 00:00:01 UTC');

        $this->record(new WindowReading($this->claude('main'), UsageWindow::Weekly, new Usage(1.0, new DateTimeImmutable('2026-11-12T00:00:00Z'))));

        self::assertSame([1.0], $this->weeklyPercentsOf($this->claude('main')));
    }

    public function testAWeeklyReadingWithoutAResetTimeIsNotKeptAsTheWeeksFirst(): void
    {
        $this->record(new WindowReading($this->claude('main'), UsageWindow::Weekly, new Usage(10.0, null)));
        $this->clock->sleep(600);
        $this->record($this->reading($this->claude('main'), UsageWindow::Weekly, 20.0));
        $this->clock->sleep(600);

        $this->record($this->reading($this->claude('main'), UsageWindow::Weekly, 30.0));

        self::assertSame([20.0, 30.0], $this->weeklyPercentsOf($this->claude('main')));
    }

    public function testTheFiveHourWindowKeepsOnlyItsLatestReadingBesideAWeeksFirst(): void
    {
        $this->record($this->reading($this->claude('main'), UsageWindow::Weekly, 10.0));
        foreach ([40.0, 50.0] as $percent) {
            $this->clock->sleep(600);
            $this->record($this->reading($this->claude('main'), UsageWindow::FiveHour, $percent));
        }

        self::assertSame(2, $this->entities->getRepository(WindowReadingRecord::class)->count());
    }

    public function testWeeklyReadingsOfAnotherAccountOrProviderAreNotListed(): void
    {
        $this->record($this->reading($this->claude('second'), UsageWindow::Weekly, 10.0));
        $this->record($this->reading(new Account(Provider::OpenAi, 'main'), UsageWindow::Weekly, 10.0));
        $this->record($this->reading($this->claude('main'), UsageWindow::FiveHour, 10.0));

        self::assertSame([], $this->measured->weeklyReadingsOf($this->claude('main')));
    }

    public function testAWeeklyReadingStoredLateKeepsTheWeeksFirstAndTheFresherOne(): void
    {
        $this->record($this->reading($this->claude('main'), UsageWindow::Weekly, 10.0));
        $this->clock->sleep(60);
        $delayed = $this->delayedWorker($this->reading($this->claude('main'), UsageWindow::Weekly, 43.0));

        self::assertSame(ReadingOutcome::Recorded, $delayed->record($this->reading($this->claude('main'), UsageWindow::Weekly, 42.0)));

        self::assertSame([10.0, 42.0, 43.0], $this->weeklyPercentsOf($this->claude('main')));
        self::assertSame(43.0, $this->measured->of($this->claude('main'), UsageWindow::Weekly)?->usage->usedPercent);
    }

    public function testAWeekTheVendorEndedEarlyIsNotTheBaselineOfTheNextWeek(): void
    {
        $this->record(new WindowReading($this->claude('main'), UsageWindow::Weekly, new Usage(70.0, new DateTimeImmutable('2026-11-07T00:00:00Z'))));
        $this->clock->sleep(86400);
        $this->record(new WindowReading($this->claude('main'), UsageWindow::Weekly, new Usage(5.0, new DateTimeImmutable('2026-11-09T00:00:00Z'))));
        $this->clock->sleep(86400);
        $this->record(new WindowReading($this->claude('main'), UsageWindow::Weekly, new Usage(10.0, new DateTimeImmutable('2026-11-09T00:00:00Z'))));

        self::assertSame([5.0, 10.0], $this->weeklyPercentsOf($this->claude('main')));
    }

    public function testAnEarlierWeeklyReadingCommittedBeforeTheCleanupBecomesTheWeeksFirst(): void
    {
        $this->record($this->reading($this->claude('main'), UsageWindow::Weekly, 20.0));
        $this->clock->sleep(86400);
        $write = "INSERT INTO budget_window_reading (provider, account, usage_window, used_percent, resets_at, taken_at) VALUES ('claude_code', 'main', 'weekly', 5.0, '2026-11-05 00:00:00', '2026-11-01 07:00:00')";
        $connection = DriverManager::getConnection($this->entities->getConnection()->getParams(), new Configuration()->setMiddlewares([new AnotherWorkerWritesBeforeTheCleanup($write)]));
        $worker = new DoctrineMeasuredUse(new EntityManager($connection, $this->entities->getConfiguration()), $this->clock, new EventDispatcher(), $this->accountLock());

        $connection->transactional(function () use ($worker): void {
            self::assertSame(ReadingOutcome::Recorded, $worker->record($this->reading($this->claude('main'), UsageWindow::Weekly, 30.0)));
        });

        // The 20 stays beside it, because the delete spares the week up to the first reading it chose before; the forecast measures from the 5.
        self::assertSame([5.0, 20.0, 30.0], $this->weeklyPercentsOf($this->claude('main')));
    }

    public function testAWeeklyReadingWithoutAResetTimeKeepsTheWeeksFirst(): void
    {
        $this->record($this->reading($this->claude('main'), UsageWindow::Weekly, 5.0));
        $this->clock->sleep(86400);
        $this->record(new WindowReading($this->claude('main'), UsageWindow::Weekly, new Usage(10.0, null)));
        $this->clock->sleep(86400);

        $this->record($this->reading($this->claude('main'), UsageWindow::Weekly, 15.0));

        self::assertSame([5.0, 15.0], $this->weeklyPercentsOf($this->claude('main')));
    }

    public function testAWeeklyReadingWithoutAResetTimeReplacesAnOlderOneWithoutOne(): void
    {
        $this->record(new WindowReading($this->claude('main'), UsageWindow::Weekly, new Usage(10.0, null)));
        $this->clock->sleep(600);

        $this->record(new WindowReading($this->claude('main'), UsageWindow::Weekly, new Usage(20.0, null)));

        self::assertSame([20.0], $this->weeklyPercentsOf($this->claude('main')));
    }

    public function testAReadingWhoseResetHadPassedIsNotTheBaselineOfAWeekResettingCloseAfterIt(): void
    {
        $this->clock->modify('2026-11-04 23:00:00 UTC');
        $this->record(new WindowReading($this->claude('main'), UsageWindow::Weekly, new Usage(10.0, new DateTimeImmutable('2026-11-04T23:20:00Z'))));
        $this->clock->sleep(1800);

        $this->record(new WindowReading($this->claude('main'), UsageWindow::Weekly, new Usage(15.0, new DateTimeImmutable('2026-11-05T00:10:00Z'))));

        self::assertSame([15.0], $this->weeklyPercentsOf($this->claude('main')));
    }

    // Decided as fail-closed: the late reading of another reset drops the week's first, so the room is unknown until the next reading of the week measures from the latest.
    public function testAReadingOfAnotherResetStoredLateLeavesTheRoomUnknownUntilTheNextReadingOfTheWeek(): void
    {
        $this->record($this->reading($this->claude('main'), UsageWindow::Weekly, 10.0));
        $this->clock->sleep(60);
        $slowClock = self::createStub(ClockInterface::class);
        $slowClock->method('now')->willReturnCallback(function (): DateTimeImmutable {
            $stampedAt = $this->clock->now();
            foreach ([20.0, 30.0] as $percent) {
                $this->clock->sleep(60);
                $this->record($this->reading($this->claude('main'), UsageWindow::Weekly, $percent));
            }

            return $stampedAt;
        });
        $late = new WindowReading($this->claude('main'), UsageWindow::Weekly, new Usage(25.0, new DateTimeImmutable('2026-11-05T02:00:00Z')));

        self::assertSame(ReadingOutcome::Recorded, new DoctrineMeasuredUse($this->entities, $slowClock, new EventDispatcher(), $this->accountLock())->record($late));
        self::assertNull($this->roomAtResetOf($this->claude('main')));

        $this->clock->sleep(60);
        $this->record($this->reading($this->claude('main'), UsageWindow::Weekly, 30.0));
        self::assertSame(70.0, $this->roomAtResetOf($this->claude('main')));
    }

    public function testAReadingIsVisibleToAnotherWorker(): void
    {
        $this->record($this->reading($this->claude('main'), UsageWindow::FiveHour, 61.0));
        $this->entities->clear();

        self::assertSame(61.0, $this->measured->of($this->claude('main'), UsageWindow::FiveHour)?->usage->usedPercent);
    }

    // The insert and its cleanup share one transaction, so another worker's reading of the same second lands before it, and the higher position is the latest.
    public function testOfTwoWorkersRecordingOneWindowInOneSecondTheReadingStoredLastStays(): void
    {
        $other = $this->worker(new EventManager());
        $stampedFirst = self::createStub(ClockInterface::class);
        $stampedFirst->method('now')->willReturnCallback(function () use ($other): DateTimeImmutable {
            self::assertSame(ReadingOutcome::Recorded, $other->record($this->reading($this->claude('main'), UsageWindow::FiveHour, 43.0)));

            return $this->clock->now();
        });

        self::assertSame(ReadingOutcome::Recorded, new DoctrineMeasuredUse($this->entities, $stampedFirst, new EventDispatcher(), $this->accountLock())->record($this->reading($this->claude('main'), UsageWindow::FiveHour, 42.0)));

        self::assertSame(42.0, $this->measured->of($this->claude('main'), UsageWindow::FiveHour)?->usage->usedPercent);
        self::assertSame(1, $this->entities->getRepository(WindowReadingRecord::class)->count());
    }

    // The other worker commits its reading after this worker's insert and before its cleanup, as a read-committed engine allows; the cleanup then still must not drop it.
    public function testAReadingAnotherWorkerCommitsBetweenTheInsertAndTheCleanupIsNotDeleted(): void
    {
        $write = "INSERT INTO budget_window_reading (provider, account, usage_window, used_percent, resets_at, taken_at) VALUES ('claude_code', 'main', 'five-hour', 43.0, NULL, '2026-11-01 08:00:00')";
        $connection = DriverManager::getConnection($this->entities->getConnection()->getParams(), new Configuration()->setMiddlewares([new AnotherWorkerWritesBeforeTheCleanup($write)]));
        $worker = new DoctrineMeasuredUse(new EntityManager($connection, $this->entities->getConfiguration()), $this->clock, new EventDispatcher(), $this->accountLock());

        self::assertSame(ReadingOutcome::Recorded, $worker->record($this->reading($this->claude('main'), UsageWindow::FiveHour, 42.0)));

        self::assertSame(43.0, $this->measured->of($this->claude('main'), UsageWindow::FiveHour)?->usage->usedPercent);
        self::assertSame(2, $this->entities->getRepository(WindowReadingRecord::class)->count());
    }

    public function testAReadingStampedEarlierButStoredAfterAFresherOneLeavesTheFresherOneAsTheMeasuredUse(): void
    {
        $delayed = $this->delayedWorker($this->reading($this->claude('main'), UsageWindow::FiveHour, 43.0));

        self::assertSame(ReadingOutcome::Recorded, $delayed->record($this->reading($this->claude('main'), UsageWindow::FiveHour, 42.0)));

        $use = $this->measured->of($this->claude('main'), UsageWindow::FiveHour);
        self::assertSame(43.0, $use?->usage->usedPercent);
        self::assertEquals(new DateTimeImmutable('2026-11-01T08:01:00Z'), $use->takenAt);
    }

    public function testTheNextReadingAfterOneStoredLateLeavesOneRowForTheWindow(): void
    {
        $delayed = $this->delayedWorker($this->reading($this->claude('main'), UsageWindow::FiveHour, 43.0));
        self::assertSame(ReadingOutcome::Recorded, $delayed->record($this->reading($this->claude('main'), UsageWindow::FiveHour, 42.0)));
        $this->clock->sleep(60);

        $this->record($this->reading($this->claude('main'), UsageWindow::FiveHour, 44.0));

        self::assertSame(1, $this->entities->getRepository(WindowReadingRecord::class)->count());
        self::assertSame(44.0, $this->measured->of($this->claude('main'), UsageWindow::FiveHour)?->usage->usedPercent);
    }

    protected function setUp(): void
    {
        $entities = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entities);
        $this->entities = $entities;
        EmptyDatabase::rowsIn(self::getContainer());
        $this->clock = new MockClock('2026-11-01 08:00:00 UTC');
        $this->measured = new DoctrineMeasuredUse($entities, $this->clock, new EventDispatcher(), $this->accountLock());
    }

    // Its clock is read before another worker stores a fresher reading, so its own, older reading is the one stored last.
    private function delayedWorker(WindowReading $fresher): DoctrineMeasuredUse
    {
        $slowClock = self::createStub(ClockInterface::class);
        $slowClock->method('now')->willReturnCallback(function () use ($fresher): DateTimeImmutable {
            $stampedAt = $this->clock->now();
            $this->clock->sleep(60);
            $this->record($fresher);

            return $stampedAt;
        });

        return new DoctrineMeasuredUse($this->entities, $slowClock, new EventDispatcher(), $this->accountLock());
    }

    // Its own connection and entity manager, because another messenger:consume process shares neither with this one.
    private function worker(EventManager $events): DoctrineMeasuredUse
    {
        $connection = DriverManager::getConnection($this->entities->getConnection()->getParams());

        return new DoctrineMeasuredUse(new EntityManager($connection, $this->entities->getConfiguration(), $events), $this->clock, new EventDispatcher(), $this->accountLock());
    }

    private function accountLock(): AccountReadingLock
    {
        return new AccountReadingLock(new LockFactory(new InMemoryStore()));
    }

    private function claude(string $name): Account
    {
        return new Account(Provider::ClaudeCode, $name);
    }

    // Each window resets inside its length from the clock's start, so a reading built here is always kept.
    private function reading(Account $account, UsageWindow $window, float $usedPercent): WindowReading
    {
        $resetsAt = match ($window) {
            UsageWindow::FiveHour => new DateTimeImmutable('2026-11-01T10:00:00Z'),
            UsageWindow::Weekly => new DateTimeImmutable('2026-11-05T00:00:00Z'),
        };

        return new WindowReading($account, $window, new Usage($usedPercent, $resetsAt));
    }

    private function record(WindowReading $reading): void
    {
        self::assertSame(ReadingOutcome::Recorded, $this->measured->record($reading));
    }

    private function roomAtResetOf(Account $account): ?float
    {
        $this->entities->clear();

        return new WeeklyRoomForecast($this->measured, $this->clock)->roomAtResetOf($account);
    }

    /**
     * @return list<float>
     */
    private function weeklyPercentsOf(Account $account): array
    {
        $this->entities->clear();

        return array_map(static fn (WindowUse $use): float => $use->usage->usedPercent, $this->measured->weeklyReadingsOf($account));
    }
}
