<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Ledger;

use Closure;
use DateTimeImmutable;
use Doctrine\Common\EventManager;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ConnectionException;
use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Types\Exception\InvalidFormat;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use Intakt\Core\Ledger\Contract\AppendResult;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventAppended;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\LedgerEventsAreAppendOnly;
use Intakt\Core\Ledger\Contract\Mentions;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Ledger\Contract\RecordedEvents;
use Intakt\Core\Ledger\Domain\EventRecord;
use Intakt\Core\Ledger\Infrastructure\AnnounceAfterCommit;
use Intakt\Core\Ledger\Infrastructure\AnnouncedLedger;
use Intakt\Core\Ledger\Infrastructure\AnnouncingConnection;
use Intakt\Core\Ledger\Infrastructure\DoctrineLedger;
use Intakt\Core\Ledger\Infrastructure\FailedCommitCheckMustBeUndone;
use Intakt\Core\Ledger\Infrastructure\LedgerAnnouncements;
use Intakt\Core\Ledger\Infrastructure\RefuseChangesToStoredEvents;
use Intakt\Core\Ledger\Infrastructure\UtcDateTimeImmutableType;
use Intakt\Tests\Support\KernelTestCase;
use LogicException;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Uid\Uuid;
use Throwable;

#[Group('persistence')]
#[CoversClass(AnnouncedLedger::class)]
#[CoversClass(LedgerAnnouncements::class)]
#[CoversClass(AnnounceAfterCommit::class)]
#[CoversClass(AnnouncingConnection::class)]
#[CoversClass(LedgerEventAppended::class)]
#[CoversClass(FailedCommitCheckMustBeUndone::class)]
#[CoversClass(DoctrineLedger::class)]
#[UsesClass(AppendResult::class)]
#[UsesClass(EventRecord::class)]
#[UsesClass(LedgerEvent::class)]
#[UsesClass(Mentions::class)]
#[UsesClass(RecordedEvent::class)]
#[UsesClass(RecordedEvents::class)]
#[UsesClass(RefuseChangesToStoredEvents::class)]
#[UsesClass(UtcDateTimeImmutableType::class)]
final class AnnouncedLedgerTest extends KernelTestCase
{
    private const string FIRST = '{"n":"A"}';

    private const string SECOND = '{"n":"B"}';

    /**
     * @var list<RecordedEvent>
     */
    private array $announced = [];

    private Connection $connection;

    private EntityManager $manager;

    private Ledger $ledger;

    private EventDispatcher $dispatcher;

    public function testAnEventAppendedOutsideATransactionIsAnnouncedAtOnceWithItsStoredIdAndTime(): void
    {
        $this->appendOne();
        $this->manager->clear();

        self::assertSame($this->storedIds(), $this->announcedIds());
        $stored = iterator_to_array($this->ledger->readInOrder())[0];
        self::assertSame($stored->recordedAt->format('Y-m-d H:i:s.u e'), $this->announced[0]->recordedAt->format('Y-m-d H:i:s.u e'));
    }

    public function testAListenerThatFailsOutsideATransactionLeavesTheAppendSucceeded(): void
    {
        $this->dispatcher->addListener(LedgerEventAppended::class, static fn () => throw new RuntimeException('listener failed'));

        $this->appendOne();

        self::assertSame($this->storedIds(), $this->announcedIds());
        $this->assertListenerFailureLoggedFor(...$this->storedIds());
    }

    public function testAListenerThatFailsAtCommitLeavesTheCommitSucceededAndTheOtherEventsAnnounced(): void
    {
        $this->dispatcher->addListener(LedgerEventAppended::class, static fn () => throw new RuntimeException('listener failed'));
        $thrown = null;

        try {
            $this->connection->transactional(function (): void {
                $this->appendOne();
                $this->appendOne();
            });
        } catch (RuntimeException $failure) {
            $thrown = $failure->getMessage();
        }

        self::assertNull($thrown, 'a listener failure surfaced as a failed commit although the rows are stored');
        self::assertCount(2, $this->storedIds());
        self::assertSame($this->storedIds(), $this->announcedIds());
        $this->assertListenerFailureLoggedFor(...$this->storedIds());
    }

    public function testAnEventAppendedInsideATransactionIsAnnouncedOnlyOnceTheTransactionCommits(): void
    {
        $this->connection->transactional(function (): void {
            $this->appendOne();
            self::assertSame([], $this->announced);
        });

        self::assertCount(1, $this->announced);
        self::assertSame($this->storedIds(), $this->announcedIds());
    }

    public function testEventsOfOneTransactionAreAnnouncedInLedgerOrder(): void
    {
        $this->connection->transactional(function (): void {
            $this->appendOne();
            $this->connection->transactional(fn () => $this->appendOne());
            $this->appendOne();
        });

        self::assertCount(3, $this->announced);
        self::assertSame($this->storedIds(), $this->announcedIds());
    }

    public function testARollbackToAPlainSavepointAnnouncesOnlyTheEventsStillStored(): void
    {
        $this->assertRolledBackToAnnouncesWhatIsStored('SAVEPOINT plain', 'ROLLBACK TO plain');
    }

    public function testARollbackToAQuotedSavepointAnnouncesOnlyTheEventsStillStored(): void
    {
        $this->assertRolledBackToAnnouncesWhatIsStored('SAVEPOINT "say ""hi"""', 'ROLLBACK TRANSACTION TO SAVEPOINT [say "hi"]');
    }

    public function testARollbackToACommentedSavepointAnnouncesOnlyTheEventsStillStored(): void
    {
        $this->assertRolledBackToAnnouncesWhatIsStored('SAVEPOINT /* before the work */ work', "-- undo the work\nROLLBACK /* all of it */ TO work");
    }

    public function testARollbackToAnUpperCaseSavepointAnnouncesOnlyTheEventsStillStored(): void
    {
        $this->assertRolledBackToAnnouncesWhatIsStored('SAVEPOINT work', 'ROLLBACK TO SAVEPOINT WORK');
    }

    public function testSavepointsNamedOnlyApartByCaseAnnounceExactlyWhatTheDatabaseKept(): void
    {
        $this->connection->transactional(function (): void {
            $this->appendOne();
            $this->connection->executeStatement('SAVEPOINT "Outer"');
            $this->appendOne();
            $this->connection->executeStatement('SAVEPOINT "outer"');
            $this->appendOne();
            $this->connection->executeStatement('ROLLBACK TO "Outer"');
            $this->appendOne();
            $this->connection->executeStatement('ROLLBACK TO "outer"');
            $this->appendOne();
        });

        self::assertNotSame([], $this->storedIds());
        self::assertSame($this->storedIds(), $this->announcedIds());
    }

    public function testARollbackPreparedBeforeTheAppendAndRunAfterItAnnouncesOnlyTheEventsStillStored(): void
    {
        $this->connection->transactional(function (): void {
            $this->appendOne();
            $this->connection->executeStatement('SAVEPOINT work');
            $rollback = $this->connection->prepare('ROLLBACK TO work');
            $this->appendOne();
            $rollback->executeStatement();
        });

        self::assertCount(1, $this->storedIds());
        self::assertSame($this->storedIds(), $this->announcedIds());
    }

    public function testTheSamePreparedRollbackRunTwiceWithAnAppendBetweenAnnouncesOnlyTheEventsStillStored(): void
    {
        $this->connection->transactional(function (): void {
            $this->connection->executeStatement('SAVEPOINT work');
            $rollback = $this->connection->prepare('ROLLBACK TO work');
            $this->appendOne();
            $rollback->executeStatement();
            $this->appendOne();
            $rollback->executeStatement();
            $this->appendOne();
        });

        self::assertCount(1, $this->storedIds());
        self::assertSame($this->storedIds(), $this->announcedIds());
    }

    public function testAFullRollbackAnnouncesNothing(): void
    {
        $thrown = null;

        try {
            $this->connection->transactional(function (): void {
                $this->appendOne();

                throw new LogicException('the work failed');
            });
        } catch (LogicException $failure) {
            $thrown = $failure;
        }

        self::assertInstanceOf(LogicException::class, $thrown);
        self::assertSame([], $this->storedIds());
        self::assertSame([], $this->announcedIds());
    }

    public function testAnAppendAfterAnOuterRollbackTakesTheFreedPositionAndLeavesOnlyItself(): void
    {
        $this->connection->beginTransaction();
        $this->appendPayload(self::FIRST);
        $this->connection->rollBack();

        $second = $this->appendPayload(self::SECOND);

        $this->assertOnlyStored($second);
    }

    public function testAnAppendAfterASavepointRollbackTakesTheFreedPositionAndCommitsOnlyItself(): void
    {
        $this->connection->beginTransaction();
        $this->connection->beginTransaction();
        $this->appendPayload(self::FIRST);
        $this->connection->rollBack();
        self::assertSame(1, $this->connection->getTransactionNestingLevel());

        $second = $this->appendPayload(self::SECOND);
        $this->connection->commit();

        $this->assertOnlyStored($second);
    }

    public function testAnEventReadByKindBeforeAnOuterRollbackLeavesNoStaleRecordForTheNextAppend(): void
    {
        $this->connection->beginTransaction();
        $this->appendPayload(self::FIRST);
        self::assertSame([self::FIRST], $this->payloadsOf($this->ledger->readOfKind(LedgerEventKind::OwnerAsked)));
        $this->connection->rollBack();

        $second = $this->appendPayload(self::SECOND);

        $this->assertOnlyStored($second);
    }

    public function testAnEventReadByKindBeforeASavepointRollbackLeavesNoStaleRecordForTheNextAppend(): void
    {
        $this->connection->beginTransaction();
        $this->connection->beginTransaction();
        $this->appendPayload(self::FIRST);
        self::assertSame([self::FIRST], $this->payloadsOf($this->ledger->readOfKind(LedgerEventKind::OwnerAsked)));
        $this->connection->rollBack();
        self::assertSame(1, $this->connection->getTransactionNestingLevel());

        $second = $this->appendPayload(self::SECOND);
        $this->connection->commit();

        $this->assertOnlyStored($second);
    }

    public function testAReadByKindThatFailsOnALaterRowLeavesNoStaleRecordForTheNextAppend(): void
    {
        $this->connection->beginTransaction();
        $this->appendPayload(self::FIRST);
        $this->storeRowWithAnUnreadableTime();
        $this->assertReadFailsOnTheTime(fn (): RecordedEvents => $this->ledger->readOfKind(LedgerEventKind::OwnerAsked));
        $this->connection->rollBack();

        $second = $this->appendPayload(self::SECOND);

        $this->assertOnlyStored($second);
    }

    public function testAMentionReadThatFailsOnALaterRowLeavesNoStaleRecordForTheNextAppend(): void
    {
        $this->connection->beginTransaction();
        $this->connection->beginTransaction();
        $this->appendPayload(self::FIRST);
        $this->storeRowWithAnUnreadableTime();
        $this->assertReadFailsOnTheTime(fn (): RecordedEvents => $this->ledger->readMentioning(new Mentions('"n"')));
        $this->connection->rollBack();

        $second = $this->appendPayload(self::SECOND);
        $this->connection->commit();

        $this->assertOnlyStored($second);
    }

    public function testAReadThatFailsKeepsARecordScheduledForUpdateSoTheFlushStillRefusesIt(): void
    {
        $record = $this->recordStoredPastTheLedger();
        $this->manager->getUnitOfWork()->scheduleForUpdate($record);
        $this->storeRowWithAnUnreadableTime();
        $this->assertReadFailsOnTheTime(fn (): RecordedEvents => $this->ledger->readInOrder());

        $this->expectException(LedgerEventsAreAppendOnly::class);

        $this->manager->flush();
    }

    public function testAReadKeepsARecordScheduledForRemovalSoTheFlushStillRefusesIt(): void
    {
        $record = $this->recordStoredPastTheLedger();
        $this->manager->remove($record);
        $this->ledger->readInOrder();

        $this->expectException(LedgerEventsAreAppendOnly::class);

        $this->manager->flush();
    }

    public function testAReadKeepsARecordScheduledForUpdateSoTheFlushStillRefusesIt(): void
    {
        $record = $this->recordStoredPastTheLedger();
        $this->manager->getUnitOfWork()->scheduleForUpdate($record);
        $this->ledger->readOfKind(LedgerEventKind::OwnerAsked);

        $this->expectException(LedgerEventsAreAppendOnly::class);

        $this->manager->flush();
    }

    public function testACommitTheDatabaseRefusesAnnouncesNothing(): void
    {
        $this->connection->executeStatement('PRAGMA foreign_keys = ON');
        $this->connection->executeStatement('CREATE TABLE board (id INTEGER PRIMARY KEY)');
        $this->connection->executeStatement('CREATE TABLE card (board_id INTEGER REFERENCES board (id) DEFERRABLE INITIALLY DEFERRED)');
        $this->connection->beginTransaction();
        $this->appendOne();
        $this->connection->executeStatement('INSERT INTO card (board_id) VALUES (7)');

        try {
            $this->connection->commit();
            self::fail('The refused commit was not reported.');
        } catch (DriverException) {
            // SQLite keeps the transaction open after a refused commit, while DBAL counts it as ended.
            $native = $this->connection->getNativeConnection();
            self::assertInstanceOf(PDO::class, $native);
            $native->rollBack();
        }

        self::assertSame([], $this->storedIds());
        self::assertSame([], $this->announcedIds());
    }

    public function testACheckThatCannotReadTheLedgerAnnouncesNothingAndTheCommitGoesOn(): void
    {
        $this->connection->transactional(function (): void {
            $this->appendOne();
            $this->connection->executeStatement('ALTER TABLE ledger_event RENAME TO ledger_event_kept');
        });

        self::assertLoggedError('error', 'The ledger could not read which held events are stored, so none of the 1 is announced.');
        self::assertSame([], $this->announced);
        self::assertCount(1, $this->connection->fetchFirstColumn('SELECT id FROM ledger_event_kept'));
    }

    public function testACheckThatFailsOnADatabaseThatAbortsTheTransactionStillLetsTheCommitStoreTheWork(): void
    {
        $this->connectWith(new AbortTransactionOnFailedStatement());

        $this->connection->transactional(function (): void {
            $this->appendOne();
            $this->connection->executeStatement('ALTER TABLE ledger_event RENAME TO ledger_event_kept');
        });

        self::assertLoggedError('error', 'The ledger could not read which held events are stored, so none of the 1 is announced.');
        self::assertSame([], $this->announced);
        self::assertCount(1, $this->connection->fetchFirstColumn('SELECT id FROM ledger_event_kept'));
    }

    public function testACheckThatFailsAndCannotBeUndoneFailsTheCommitAndStoresAndAnnouncesNothing(): void
    {
        $this->connectWith(new AbortTransactionOnFailedStatement(), new RefuseRollbackToSavepoint());
        $this->connection->executeStatement('CREATE TABLE other_work (id INTEGER)');
        $this->connection->beginTransaction();
        $this->connection->executeStatement('INSERT INTO other_work VALUES (1)');
        $this->appendOne();
        $this->connection->executeStatement('ALTER TABLE ledger_event RENAME TO ledger_event_kept');
        $thrown = null;

        try {
            $this->connection->commit();
        } catch (RuntimeException $failure) {
            $thrown = $failure;
        }

        self::assertInstanceOf(FailedCommitCheckMustBeUndone::class, $thrown, 'the commit reported success although the database rolled the transaction back');
        self::assertStringContainsString('intakt_ledger_commit_check', $thrown->getMessage());
        self::assertFalse($this->connection->isTransactionActive());
        self::assertSame([], $this->announced);
        self::assertSame([], $this->storedIds());
        self::assertSame([], $this->connection->fetchFirstColumn('SELECT id FROM other_work'));
    }

    public function testACommitWhoseCheckCannotBeUndoneLeavesNoEventBehindForTheNextCommit(): void
    {
        $this->connectWith(new AbortTransactionOnFailedStatement(), new RefuseRollbackToSavepoint());

        $this->connection->beginTransaction();
        $this->appendOne();
        $this->connection->executeStatement('ALTER TABLE ledger_event RENAME TO ledger_event_kept');

        $thrown = null;

        try {
            $this->connection->commit();
        } catch (RuntimeException $failure) {
            $thrown = $failure;
        }

        self::assertInstanceOf(FailedCommitCheckMustBeUndone::class, $thrown);

        $this->connection->transactional(function (): void {
            $this->appendOne();
        });

        self::assertCount(1, $this->storedIds());
        self::assertSame($this->storedIds(), $this->announcedIds());
    }

    public function testALoggerThatFailsOnAListenerFailureLeavesTheAppendSucceeded(): void
    {
        $logger = self::createStub(LoggerInterface::class);
        $logger->method('error')->willThrowException(new RuntimeException('logger failed'));
        $registry = $this->registry();
        $announcements = new LedgerAnnouncements($registry, $this->dispatcher, $logger);
        $ledger = new AnnouncedLedger(new DoctrineLedger($registry, new MockClock()), $announcements, $registry, new MockClock());
        $this->dispatcher->addListener(LedgerEventAppended::class, static fn () => throw new RuntimeException('listener failed'));

        $errorLog = $this->phpErrorLogDuring(static function () use ($ledger): void {
            self::assertTrue($ledger->append(new LedgerEvent(LedgerEventKind::OwnerAsked, '{}'))->succeeded());
        });

        self::assertSame($this->storedIds(), $this->announcedIds());
        self::assertCount(1, $this->storedIds());
        self::assertStringContainsString("The ledger's logger failed (RuntimeException) while reporting: A listener failed on the stored ledger event", $errorLog);
    }

    public function testTheErrorLogOfAFailingLoggerNamesItsExceptionClassAndNotItsMessage(): void
    {
        $logger = self::createStub(LoggerInterface::class);
        $logger->method('error')->willThrowException(new RuntimeException('text the logger would have redacted'));
        $registry = $this->registry();
        $ledger = new AnnouncedLedger(new DoctrineLedger($registry, new MockClock()), new LedgerAnnouncements($registry, $this->dispatcher, $logger), $registry, new MockClock());
        $this->dispatcher->addListener(LedgerEventAppended::class, static fn () => throw new RuntimeException('listener failed'));

        $errorLog = $this->phpErrorLogDuring(static function () use ($ledger): void {
            self::assertTrue($ledger->append(new LedgerEvent(LedgerEventKind::OwnerAsked, '{}'))->succeeded());
        });

        self::assertStringContainsString(RuntimeException::class, $errorLog);
        self::assertStringNotContainsString('text the logger would have redacted', $errorLog);
    }

    public function testTheErrorLogOfALoggerFailingWithAnAnonymousExceptionKeepsTheWholeReport(): void
    {
        $logger = self::createStub(LoggerInterface::class);
        $logger->method('error')->willThrowException(new class('anonymous logger secret') extends RuntimeException {});
        $registry = $this->registry();
        $ledger = new AnnouncedLedger(new DoctrineLedger($registry, new MockClock()), new LedgerAnnouncements($registry, $this->dispatcher, $logger), $registry, new MockClock());
        $this->dispatcher->addListener(LedgerEventAppended::class, static fn () => throw new RuntimeException('listener failed'));

        $errorLog = $this->phpErrorLogDuring(static function () use ($ledger): void {
            self::assertTrue($ledger->append(new LedgerEvent(LedgerEventKind::OwnerAsked, '{}'))->succeeded());
        });

        self::assertStringContainsString('(RuntimeException@anonymous) while reporting: A listener failed on the stored ledger event', $errorLog);
        self::assertStringNotContainsString('anonymous logger secret', $errorLog);
    }

    public function testARefusedReleaseOfTheCheckSavepointStoresTheWorkAndAnnouncesNothing(): void
    {
        $this->connectWith(new AbortTransactionOnFailedStatement(), new RefuseReleaseSavepoint());
        $this->connection->executeStatement('CREATE TABLE other_work (id INTEGER)');

        $this->connection->transactional(function (): void {
            $this->connection->executeStatement('INSERT INTO other_work VALUES (1)');
            $this->appendOne();
        });

        self::assertLoggedError('error', 'The ledger could not read which held events are stored, so none of the 1 is announced.');
        self::assertSame([], $this->announced);
        self::assertCount(1, $this->storedIds());
        self::assertSame([1], $this->connection->fetchFirstColumn('SELECT id FROM other_work'));
    }

    public function testARefusedReleaseWhoseUndoFailsTooFailsTheCommitAndStoresNothing(): void
    {
        $this->connectWith(new AbortTransactionOnFailedStatement(), new RefuseReleaseSavepoint(), new RefuseRollbackToSavepoint());
        $this->connection->beginTransaction();
        $this->appendOne();
        $thrown = null;

        try {
            $this->connection->commit();
        } catch (RuntimeException $failure) {
            $thrown = $failure;
        }

        self::assertInstanceOf(FailedCommitCheckMustBeUndone::class, $thrown);
        self::assertFalse($this->connection->isTransactionActive());
        self::assertSame([], $this->announced);
        self::assertSame([], $this->storedIds());
    }

    public function testACheckThatCannotBeUndoneRunThroughTransactionalStoresAndAnnouncesNothingAndLeavesNoTransactionOpen(): void
    {
        $this->connectWith(new AbortTransactionOnFailedStatement(), new RefuseRollbackToSavepoint());
        $this->connection->executeStatement('CREATE TABLE other_work (id INTEGER)');
        $thrown = null;

        try {
            $this->connection->transactional(function (): void {
                $this->connection->executeStatement('INSERT INTO other_work VALUES (1)');
                $this->appendOne();
                $this->connection->executeStatement('ALTER TABLE ledger_event RENAME TO ledger_event_kept');
            });
        } catch (RuntimeException|ConnectionException $failure) {
            $thrown = $failure;
        }

        self::assertTrue($this->chainHolds($thrown, FailedCommitCheckMustBeUndone::class), 'the commit reported success although the database rolled the transaction back');
        self::assertFalse($this->connection->isTransactionActive());
        self::assertSame([], $this->announced);
        self::assertSame([], $this->storedIds());
        self::assertSame([], $this->connection->fetchFirstColumn('SELECT id FROM other_work'));
    }

    public function testALoggerThatFailsOnAFailedCheckLeavesTheCommitSucceeded(): void
    {
        $logger = self::createStub(LoggerInterface::class);
        $logger->method('error')->willThrowException(new RuntimeException('logger failed'));
        $this->connectWith(new AnnounceAfterCommit($announcements = new LedgerAnnouncements($this->registry(), $this->dispatcher, $logger)));
        $ledger = new AnnouncedLedger(new DoctrineLedger($this->registry(), new MockClock()), $announcements, $this->registry(), new MockClock());

        $errorLog = $this->phpErrorLogDuring(fn () => $this->connection->transactional(function () use ($ledger): void {
            self::assertTrue($ledger->append(new LedgerEvent(LedgerEventKind::OwnerAsked, '{}'))->succeeded());
            $this->connection->executeStatement('ALTER TABLE ledger_event RENAME TO ledger_event_kept');
        }));

        self::assertStringContainsString("The ledger's logger failed (RuntimeException) while reporting: The ledger could not read which held events are stored", $errorLog);
        self::assertSame([], $this->announced);
        self::assertCount(1, $this->connection->fetchFirstColumn('SELECT id FROM ledger_event_kept'));
    }

    public function testAFailedAppendAnnouncesNothing(): void
    {
        $refusing = self::createStub(Ledger::class);
        $refusing->method('append')->willReturn(AppendResult::failed('disk full'));
        $ledger = new AnnouncedLedger($refusing, $this->announcements(), $this->registry(), new MockClock());

        self::assertFalse($ledger->append(new LedgerEvent(LedgerEventKind::OwnerAsked, '{}'))->succeeded());

        self::assertSame([], $this->announced);
    }

    public function testAnIdWithoutATimeIsAnnouncedAtTheClocksMoment(): void
    {
        $ledger = self::createStub(Ledger::class);
        $ledger->method('append')->willReturn(AppendResult::appended(Uuid::v4()));

        $result = new AnnouncedLedger($ledger, $this->announcements(), $this->registry(), new MockClock('2026-11-28 10:00:00', 'Europe/Berlin'))->append(new LedgerEvent(LedgerEventKind::OwnerAsked, '{}'));

        self::assertTrue($result->succeeded());
        self::assertSame('2026-11-28T09:00:00+00:00', $this->announced[0]->recordedAt->format(DATE_ATOM));
    }

    public function testTheReadsGoToTheDecoratedLedger(): void
    {
        $older = $this->ledger->append(new LedgerEvent(LedgerEventKind::ReviewerStarted, '{"n":1}', 'r1'));
        $newer = $this->ledger->append(new LedgerEvent(LedgerEventKind::ReviewerStarted, '{"n":2}', 'r1'));

        self::assertTrue($older->succeeded());
        self::assertSame($newer->id?->toRfc4122(), $this->ledger->newestOfKindAbout(LedgerEventKind::ReviewerStarted, 'r1')?->id->toRfc4122());
        self::assertCount(2, $this->ledger->readOfKindAbout(LedgerEventKind::ReviewerStarted, 'r1'));
        self::assertCount(2, $this->ledger->readOfKind(LedgerEventKind::ReviewerStarted));
        self::assertCount(0, $this->ledger->readOfKindWithoutSubject(LedgerEventKind::ReviewerStarted));
        self::assertCount(1, $this->ledger->readMentioning(new Mentions('"n":2')));
        self::assertCount(1, $this->ledger->readOfKindsMentioning(new Mentions('"n":1'), LedgerEventKind::ReviewerStarted));
        self::assertCount(0, $this->ledger->readOfKindsMentioning(new Mentions('"n":1'), LedgerEventKind::OwnerAsked));
    }

    public function testTheApplicationLedgerAnnouncesThroughTheDefaultConnection(): void
    {
        $container = self::getContainer();

        self::assertInstanceOf(AnnouncedLedger::class, $container->get(Ledger::class));
        $connection = $container->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(Connection::class, $connection);
        self::assertNotSame([], array_filter($connection->getConfiguration()->getMiddlewares(), static fn (object $middleware): bool => $middleware instanceof AnnounceAfterCommit));
    }

    protected function setUp(): void
    {
        $this->connectWith();
    }

    private function connectWith(Middleware ...$beneath): void
    {
        $announcements = $this->announcements();
        $configuration = new Configuration();
        $configuration->setMiddlewares([...$beneath, new AnnounceAfterCommit($announcements)]);
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $configuration);

        $original = self::getContainer()->get('doctrine');
        self::assertInstanceOf(ManagerRegistry::class, $original);
        $defaultManager = $original->getManager();
        self::assertInstanceOf(EntityManagerInterface::class, $defaultManager);
        $events = $defaultManager->getEventManager();
        self::assertInstanceOf(EventManager::class, $events);
        $this->manager = new EntityManager($this->connection, $defaultManager->getConfiguration(), $events);
        new SchemaTool($this->manager)->createSchema($this->manager->getMetadataFactory()->getAllMetadata());

        $registry = $this->registry();
        $this->ledger = new AnnouncedLedger(new DoctrineLedger($registry, new MockClock('2026-11-28 12:34:56.789123')), $announcements, $registry, new MockClock());
    }

    private function appendOne(): void
    {
        self::assertTrue($this->ledger->append(new LedgerEvent(LedgerEventKind::OwnerAsked, '{}'))->succeeded());
    }

    private function recordStoredPastTheLedger(): EventRecord
    {
        $record = new EventRecord(Uuid::v7(), LedgerEventKind::OwnerAsked->value, self::FIRST, new DateTimeImmutable('2026-11-28 12:00:00'));
        $this->manager->persist($record);
        $this->manager->flush();

        return $record;
    }

    // Stored past the ledger, because only a row written outside it can carry a time the column type cannot read.
    private function storeRowWithAnUnreadableTime(): void
    {
        $this->connection->insert('ledger_event', ['id' => Uuid::v7(), 'kind' => LedgerEventKind::OwnerAsked->value, 'payload' => '{"n":"broken"}', 'recorded_at' => 'not a time'], ['id' => UuidType::NAME]);
    }

    /**
     * @param Closure(): RecordedEvents $read
     */
    private function assertReadFailsOnTheTime(Closure $read): void
    {
        $thrown = null;

        try {
            $read();
        } catch (InvalidFormat $failure) {
            $thrown = $failure;
        }

        self::assertInstanceOf(InvalidFormat::class, $thrown);
    }

    private function appendPayload(string $payload): Uuid
    {
        $id = $this->ledger->append(new LedgerEvent(LedgerEventKind::OwnerAsked, $payload))->id;
        self::assertInstanceOf(Uuid::class, $id);

        return $id;
    }

    // Position 1 is the one the undone event had, so the next event reuses it, and the manager must still be the open one.
    private function assertOnlyStored(Uuid $second): void
    {
        self::assertTrue($this->manager->isOpen());
        self::assertSame(0, $this->connection->getTransactionNestingLevel());
        self::assertSame([['1', self::SECOND]], $this->connection->fetchAllNumeric('SELECT CAST(position AS TEXT), payload FROM ledger_event'));
        self::assertSame([$second->toRfc4122()], $this->storedIds());
        self::assertSame($this->storedIds(), $this->announcedIds());
        self::assertSame([self::SECOND], $this->payloadsOf($this->ledger->readOfKind(LedgerEventKind::OwnerAsked)));
        self::assertSame([self::SECOND], $this->payloadsOf($this->ledger->readInOrder()));
        self::assertSame([$second->toRfc4122()], array_map(static fn (RecordedEvent $recorded): string => $recorded->id->toRfc4122(), iterator_to_array($this->ledger->readInOrder(), false)));
    }

    /**
     * @return list<string>
     */
    private function payloadsOf(RecordedEvents $events): array
    {
        return array_map(static fn (RecordedEvent $recorded): string => $recorded->event->payload, iterator_to_array($events, false));
    }

    /**
     * @return list<string>
     */
    private function storedIds(): array
    {
        $stored = $this->connection->fetchFirstColumn('SELECT id FROM ledger_event ORDER BY position');

        return array_map(fn (mixed $id): string => $this->rfc4122Of($this->connection->convertToPHPValue($id, UuidType::NAME)), $stored);
    }

    private function rfc4122Of(mixed $id): string
    {
        self::assertInstanceOf(Uuid::class, $id);

        return $id->toRfc4122();
    }

    /**
     * @return list<string>
     */
    private function announcedIds(): array
    {
        return array_map(static fn (RecordedEvent $recorded): string => $recorded->id->toRfc4122(), $this->announced);
    }

    private function assertRolledBackToAnnouncesWhatIsStored(string $savepoint, string $rollback): void
    {
        $this->connection->transactional(function () use ($savepoint, $rollback): void {
            $this->appendOne();
            $this->connection->executeStatement($savepoint);
            $this->appendOne();
            $this->connection->executeStatement($rollback);
            $this->appendOne();
        });

        self::assertCount(2, $this->storedIds());
        self::assertSame($this->storedIds(), $this->announcedIds());
    }

    /**
     * @param class-string<Throwable> $class
     */
    private function chainHolds(?Throwable $thrown, string $class): bool
    {
        for ($link = $thrown; $link instanceof Throwable; $link = $link->getPrevious()) {
            if ($link instanceof $class) {
                return true;
            }
        }

        return false;
    }

    private function assertListenerFailureLoggedFor(string ...$ids): void
    {
        foreach ($ids as $id) {
            self::assertLoggedError('error', "A listener failed on the stored ledger event {$id}; the event stays stored.");
        }
    }

    private function announcements(): LedgerAnnouncements
    {
        $this->dispatcher = new EventDispatcher();
        $this->dispatcher->addListener(LedgerEventAppended::class, function (LedgerEventAppended $appended): void {
            $this->announced[] = $appended->recorded;
        });
        $logger = self::getContainer()->get('logger');
        self::assertInstanceOf(LoggerInterface::class, $logger);

        return new LedgerAnnouncements($this->registry(), $this->dispatcher, $logger);
    }

    private function registry(): ManagerRegistry
    {
        $registry = self::createStub(ManagerRegistry::class);
        $registry->method('getManager')->willReturnCallback(fn (): EntityManager => $this->manager);
        $registry->method('getConnection')->willReturnCallback(fn (): Connection => $this->connection);

        return $registry;
    }

    /**
     * @param callable(): mixed $work
     */
    private function phpErrorLogDuring(callable $work): string
    {
        $file = tempnam(sys_get_temp_dir(), 'ledger-error-log');
        self::assertIsString($file);
        $before = ini_set('error_log', $file);

        try {
            $work();

            return (string) file_get_contents($file);
        } finally {
            ini_set('error_log', (string) $before);
            unlink($file);
        }
    }
}
