<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\Infrastructure;

use Doctrine\DBAL\DriverManager;
use Intakt\Core\Lanes\Infrastructure\BuildSlots;
use Intakt\Core\Lanes\Infrastructure\LedgerOpenPullRequestCounts;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Uid\Uuid;

#[Group('persistence')]
#[CoversClass(LedgerOpenPullRequestCounts::class)]
#[UsesClass(BuildSlots::class)]
final class LedgerOpenPullRequestCountsNoticeTest extends TestCase
{
    public function testTheNoticeShowsWhenTheNewestCountStillHoldsNewTasks(): void
    {
        $held = $this->recorded('{"open":1}');
        $ledger = self::createStub(Ledger::class);
        $ledger->method('newestOfKindAbout')->willReturn($held);

        self::assertTrue($this->counts($ledger)->of('alpha')->expiringRoomLiftedTheLimit());
    }

    public function testNoNoticeShowsWhenTheNewestCountIsBelowTheLimit(): void
    {
        $ledger = self::createStub(Ledger::class);
        $ledger->method('newestOfKindAbout')->willReturn($this->recorded('{"open":0}'));

        self::assertFalse($this->counts($ledger)->of('alpha')->expiringRoomLiftedTheLimit());
    }

    public function testTheNoticeShowsWhenTheSecondCountReadFindsAnotherCountAtTheLimit(): void
    {
        $ledger = self::createStub(Ledger::class);
        $ledger->method('newestOfKindAbout')->willReturnOnConsecutiveCalls($this->recorded('{"open":1}'), $this->recorded('{"open":1}'));

        self::assertTrue($this->counts($ledger)->of('alpha')->expiringRoomLiftedTheLimit());
    }

    public function testNoNoticeShowsWhenAnAdmittedBuildMarksItsSlotOnlyAfterTheShownCountIsRead(): void
    {
        $slots = $this->markedSlots(marked: false);
        $reads = 0;
        $ledger = self::createStub(Ledger::class);
        $ledger->method('newestOfKindAbout')->willReturnCallback(function () use (&$reads, $slots): RecordedEvent {
            ++$reads;
            if (2 === $reads) {
                $slots->markStartedOnExpiringRoom(1);
            }

            return $this->recorded(3 > $reads ? '{"open":1}' : '{"open":0}');
        });

        self::assertFalse(new LedgerOpenPullRequestCounts($ledger, $slots, new NullLogger(), ['alpha' => 1], 1)->of('alpha')->expiringRoomLiftedTheLimit());
    }

    public function testNoNoticeShowsWhenTheSecondCountReadFindsACountBelowTheLimit(): void
    {
        $ledger = self::createStub(Ledger::class);
        $ledger->method('newestOfKindAbout')->willReturnOnConsecutiveCalls($this->recorded('{"open":1}'), $this->recorded('{"open":0}'));

        self::assertFalse($this->counts($ledger)->of('alpha')->expiringRoomLiftedTheLimit());
    }

    public function testNoNoticeShowsWhenTheBuildEndsBeforeACountAtTheLimitTakesEffect(): void
    {
        $slots = $this->markedSlots();
        $reads = 0;
        $ledger = self::createStub(Ledger::class);
        $ledger->method('newestOfKindAbout')->willReturnCallback(function () use (&$reads, $slots): RecordedEvent {
            ++$reads;
            if (1 === $reads) {
                return $this->recorded('{"open":0}');
            }
            self::assertTrue($slots->release(1, 'alpha', 7));

            return $this->recorded('{"open":1}');
        });

        self::assertFalse(new LedgerOpenPullRequestCounts($ledger, $slots, new NullLogger(), ['alpha' => 1], 1)->of('alpha')->expiringRoomLiftedTheLimit());
    }

    private function recorded(string $payload): RecordedEvent
    {
        return new RecordedEvent(Uuid::v7(), new LedgerEvent(LedgerEventKind::HeadsInFlightCounted, $payload, 'alpha'), new MockClock('2026-12-07 10:00:00 UTC')->now());
    }

    private function counts(Ledger $ledger): LedgerOpenPullRequestCounts
    {
        return new LedgerOpenPullRequestCounts($ledger, $this->markedSlots(), new NullLogger(), ['alpha' => 1], 1);
    }

    private function markedSlots(bool $marked = true): BuildSlots
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $connection->executeStatement('CREATE TABLE build_slot (number INTEGER PRIMARY KEY, task INTEGER, project TEXT, branch TEXT, on_expiring_room BOOLEAN NOT NULL DEFAULT 0, past_review_cap_start BLOB, past_review_cap_older_starts INTEGER)');
        $connection->executeStatement('CREATE TABLE lane_task (id INTEGER PRIMARY KEY, project TEXT, task INTEGER)');
        $slots = new BuildSlots($connection);
        $slots->open(1);
        $connection->insert('lane_task', ['id' => 10, 'project' => 'alpha', 'task' => 7]);
        $connection->executeStatement("UPDATE build_slot SET task = 10, project = 'alpha', branch = 'b7' WHERE number = 1");
        if ($marked) {
            $slots->markStartedOnExpiringRoom(1);
        }

        return $slots;
    }
}
