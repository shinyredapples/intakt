<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Ledger;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Ledger\Contract\AppendResult;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventAppended;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Ledger\Infrastructure\AnnouncedLedger;
use Intakt\Core\Ledger\Infrastructure\DoctrineLedger;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Support\KernelTestCase;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

// A competing reader in rollback journal mode refuses the commit of an append after its insert succeeded, as a busy install does; the refusal is immediate because the busy timeout is zero.
#[Group('persistence')]
#[CoversClass(DoctrineLedger::class)]
#[CoversClass(AnnouncedLedger::class)]
final class AppendAfterARefusedCommitOnSqliteTest extends KernelTestCase
{
    private const string WRITE = 'UPDATE ledger_event SET recorded_at = recorded_at WHERE payload = ?';

    private Connection $connection;

    private Connection $other;

    private Ledger $ledger;

    /** @var list<string> */
    private array $announced = [];

    public function testAnAppendWhoseCommitIsRefusedReportsALockAndLeavesTheOtherWriterFree(): void
    {
        $refused = $this->appendRefusedAtItsCommit();

        self::assertSame([false, true, 'the event was not stored: '.LockWaitTimeoutException::class], [$refused->succeeded(), $refused->wasLockedOut(), $refused->failure]);
        self::assertSame([0, false], [$this->connection->getTransactionNestingLevel(), $this->native()->inTransaction()]);
        self::assertSame(1, $this->other->executeStatement(self::WRITE, ['before']));
    }

    public function testAfterARefusedCommitTheSameConnectionCommitsAndOnlyTheLaterEventIsStoredAndAnnounced(): void
    {
        self::assertFalse($this->appendRefusedAtItsCommit()->succeeded());

        $this->connection->beginTransaction();
        self::assertSame(1, $this->connection->executeStatement(self::WRITE, ['before']));
        $this->connection->commit();
        self::assertTrue($this->ledger->append($this->event('later'))->succeeded());

        self::assertSame(['before', 'later'], $this->payloadsTheOtherConnectionSees());
        self::assertSame(['before', 'later'], $this->announced);
        self::assertSame(['before', 'later'], array_map(static fn (RecordedEvent $event): string => $event->event->payload, iterator_to_array($this->ledger->readInOrder(), false)));
    }

    public function testAnAppendLockedOutAtItsInsertLeavesNoTransactionOpen(): void
    {
        $this->other->executeStatement('BEGIN IMMEDIATE');
        $refused = $this->ledger->append($this->event('refused'));
        $this->other->executeStatement('ROLLBACK');

        self::assertTrue($refused->wasLockedOut());
        self::assertFalse($this->native()->inTransaction());
        self::assertTrue($this->ledger->append($this->event('later'))->succeeded());
        self::assertSame(['before', 'later'], $this->payloadsTheOtherConnectionSees());
    }

    public function testAnOrdinaryWriteFailureIsNoLockAndLeavesNoTransactionOpen(): void
    {
        $this->connection->executeStatement("CREATE TEMP TRIGGER refuse_append BEFORE INSERT ON ledger_event BEGIN SELECT RAISE(ABORT, 'refused'); END");
        $refused = $this->ledger->append($this->event('refused'));
        $this->connection->executeStatement('DROP TRIGGER refuse_append');

        self::assertSame([false, false], [$refused->succeeded(), $refused->wasLockedOut()]);
        self::assertFalse($this->native()->inTransaction());
        self::assertSame(['before'], $this->announced);
    }

    public function testAFailedAppendLeavesTheCallersTransactionToTheCallerWhoCommitsIt(): void
    {
        $this->connection->beginTransaction();
        $this->connection->executeStatement("UPDATE ledger_event SET subject = 'changed'");
        $this->appendRefusedByATrigger();

        self::assertSame([1, true], [$this->connection->getTransactionNestingLevel(), $this->native()->inTransaction()]);
        $this->connection->commit();
        self::assertSame('changed', $this->subjectTheOtherConnectionSees());
    }

    public function testAFailedAppendLeavesTheCallersTransactionToTheCallerWhoRollsItBack(): void
    {
        $this->connection->beginTransaction();
        $this->connection->executeStatement("UPDATE ledger_event SET subject = 'changed'");
        $this->appendRefusedByATrigger();
        $this->connection->rollBack();

        self::assertFalse($this->native()->inTransaction());
        self::assertNull($this->subjectTheOtherConnectionSees());
    }

    public function testAFailedAppendLeavesTheCallersTransactionToTheCallerWhoFailsIt(): void
    {
        try {
            $this->connection->transactional(function (): void {
                $this->connection->executeStatement("UPDATE ledger_event SET subject = 'changed'");
                $this->appendRefusedByATrigger();

                throw new RuntimeException('the caller failed');
            });
        } catch (RuntimeException $failure) {
            self::assertSame('the caller failed', $failure->getMessage());
        }

        self::assertFalse($this->native()->inTransaction());
        self::assertNull($this->subjectTheOtherConnectionSees());
        self::assertTrue($this->ledger->append($this->event('later'))->succeeded());
    }

    protected function setUp(): void
    {
        $container = self::getContainer();
        $entities = $container->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entities);
        $this->connection = $entities->getConnection();

        if (!$this->connection->getDatabasePlatform() instanceof SQLitePlatform) {
            self::markTestSkipped('Only SQLite keeps a native transaction open after a refused commit.');
        }

        EmptyDatabase::rowsIn($container);
        // Rollback journal mode, because there a reader blocks the commit of a writer; WAL would let both go on.
        self::assertSame('delete', $this->connection->fetchOne('PRAGMA journal_mode=DELETE'));
        $this->connection->executeStatement('PRAGMA busy_timeout=0');
        $this->other = DriverManager::getConnection($this->connection->getParams());
        $this->other->executeStatement('PRAGMA busy_timeout=0');

        $container->get(EventDispatcherInterface::class)->addListener(LedgerEventAppended::class, function (LedgerEventAppended $appended): void {
            $this->announced[] = $appended->recorded->event->payload;
        });
        $this->ledger = $container->get(Ledger::class);
        self::assertTrue($this->ledger->append($this->event('before'))->succeeded());
    }

    protected function tearDown(): void
    {
        if (isset($this->other)) {
            $this->other->close();
        }

        parent::tearDown();
    }

    // The reader ends right after the refusal, so whatever still blocks the other connection is the append's own transaction.
    private function appendRefusedAtItsCommit(): AppendResult
    {
        $this->other->executeStatement('BEGIN');
        $this->other->fetchOne('SELECT COUNT(*) FROM ledger_event');
        $refused = $this->ledger->append($this->event('refused'));
        $this->other->executeStatement('ROLLBACK');

        return $refused;
    }

    private function appendRefusedByATrigger(): void
    {
        $this->connection->executeStatement("CREATE TEMP TRIGGER refuse_append BEFORE INSERT ON ledger_event BEGIN SELECT RAISE(ABORT, 'refused'); END");
        self::assertFalse($this->ledger->append($this->event('refused'))->succeeded());
        $this->connection->executeStatement('DROP TRIGGER refuse_append');
    }

    private function event(string $payload): LedgerEvent
    {
        return new LedgerEvent(LedgerEventKind::HeadPending, $payload);
    }

    /**
     * @return list<mixed>
     */
    private function payloadsTheOtherConnectionSees(): array
    {
        return $this->other->fetchFirstColumn('SELECT payload FROM ledger_event ORDER BY position');
    }

    private function subjectTheOtherConnectionSees(): mixed
    {
        return $this->other->fetchOne("SELECT subject FROM ledger_event WHERE payload = 'before'");
    }

    private function native(): PDO
    {
        $native = $this->connection->getNativeConnection();
        self::assertInstanceOf(PDO::class, $native);

        return $native;
    }
}
