<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Ledger;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Logging\Middleware;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Ledger\Contract\Subjects;
use Intakt\Core\Ledger\Domain\EventRecord;
use Intakt\Core\Ledger\Infrastructure\DoctrineLedger;
use Intakt\Tests\Core\Dashboard\Infrastructure\LedgerSelects;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\Clock\MockClock;

// An explicit SQLite connection, because the query plan is read with SQLite's EXPLAIN QUERY PLAN whichever database the persistence suite runs on.
#[Group('persistence')]
#[CoversClass(DoctrineLedger::class)]
#[UsesClass(EventRecord::class)]
#[UsesClass(LedgerEvent::class)]
#[UsesClass(LedgerEventKind::class)]
#[UsesClass(RecordedEvent::class)]
#[UsesClass(Subjects::class)]
final class DoctrineLedgerOnSqliteTest extends KernelTestCase
{
    private Connection $connection;

    private LedgerSelects $selects;

    private DoctrineLedger $ledger;

    public function testTheNewestOutageLookupStopsAtTheFirstRowOfTheKindPositionIndexWithoutSortingTheHistory(): void
    {
        foreach (range(1, 20) as $outage) {
            self::assertTrue($this->ledger->append(new LedgerEvent(LedgerEventKind::OutageBegan, 'began '.$outage, 'round-'.$outage))->succeeded());
            self::assertTrue($this->ledger->append(new LedgerEvent(LedgerEventKind::OutageEnded, 'ended '.$outage))->succeeded());
        }
        $this->selects->clear();

        self::assertSame('began 20', $this->ledger->newestOfKind(LedgerEventKind::OutageBegan)?->event->payload);
        self::assertSame('ended 20', $this->ledger->newestOfKind(LedgerEventKind::OutageEnded)?->event->payload);

        self::assertCount(2, $this->selects->queries());
        foreach ($this->selects->queries() as [$sql, $params]) {
            $plan = implode(', ', array_map(static fn (mixed $detail): string => is_string($detail) ? $detail : '', array_column($this->connection->fetchAllAssociative('EXPLAIN QUERY PLAN '.$sql, $params), 'detail')));

            self::assertStringContainsString('USING INDEX ledger_event_kind_position', $plan);
            self::assertStringNotContainsString('TEMP B-TREE', $plan);
        }
    }

    public function testAnInListOfOneOutageKindAlsoStopsAtTheFirstRowOfTheKindPositionIndex(): void
    {
        $plan = implode(', ', array_map(static fn (mixed $detail): string => is_string($detail) ? $detail : '', array_column($this->connection->fetchAllAssociative('EXPLAIN QUERY PLAN SELECT position, kind, payload FROM ledger_event WHERE kind IN (?) ORDER BY position DESC LIMIT 1', [LedgerEventKind::OutageBegan->value]), 'detail')));

        self::assertStringNotContainsString('TEMP B-TREE', $plan);
    }

    // 30 failures of rounds no card shows come after the bound, so a seek by kind and place alone would walk them; the shown round and the rows without a subject are found through the subject index (#4859).
    public function testAReadFromAnEventSeeksToTheAskedSubjectsThroughTheSubjectIndex(): void
    {
        $first = $this->ledger->append(new LedgerEvent(LedgerEventKind::ReviewStarted, 'start', 'shown'))->id;
        self::assertNotNull($first);
        foreach (range(1, 30) as $round) {
            self::assertTrue($this->ledger->append(new LedgerEvent(LedgerEventKind::ReviewerFailed, 'off '.$round, 'off-'.$round))->succeeded());
        }
        self::assertTrue($this->ledger->append(new LedgerEvent(LedgerEventKind::ReviewerFailed, 'shown failed', 'shown'))->succeeded());
        self::assertTrue($this->ledger->append(new LedgerEvent(LedgerEventKind::ReviewerFailed, 'legacy failed'))->succeeded());
        $this->selects->clear();

        $payloads = array_map(static fn (RecordedEvent $event): string => $event->event->payload, iterator_to_array($this->ledger->readOfKindsFrom($first, new Subjects('shown'), LedgerEventKind::ReviewerStarted, LedgerEventKind::ReviewerFailed)));

        self::assertSame(['shown failed', 'legacy failed'], $payloads);
        self::assertCount(1, $this->selects->queries());
        [$sql, $params] = $this->selects->queries()[0];
        $plan = implode(', ', array_map(static fn (mixed $detail): string => is_string($detail) ? $detail : '', array_column($this->connection->fetchAllAssociative('EXPLAIN QUERY PLAN '.$sql, $params), 'detail')));
        self::assertStringContainsString('USING INDEX ledger_event_subject (kind=? AND subject=? AND position>?)', $plan, $plan);
        self::assertStringNotContainsString('ledger_event_kind_position', $plan, $plan);
    }

    protected function setUp(): void
    {
        $this->selects = new LedgerSelects();
        $configuration = new Configuration();
        $configuration->setMiddlewares([new Middleware($this->selects)]);
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $configuration);

        $original = self::getContainer()->get('doctrine');
        self::assertInstanceOf(ManagerRegistry::class, $original);
        $defaultManager = $original->getManager();
        self::assertInstanceOf(EntityManagerInterface::class, $defaultManager);
        $manager = new EntityManager($this->connection, $defaultManager->getConfiguration());
        new SchemaTool($manager)->createSchema($manager->getMetadataFactory()->getAllMetadata());

        $registry = self::createStub(ManagerRegistry::class);
        $registry->method('getManager')->willReturn($manager);
        $this->ledger = new DoctrineLedger($registry, new MockClock('2026-12-06 12:00:00'));
    }
}
