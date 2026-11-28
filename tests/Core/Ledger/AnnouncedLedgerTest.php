<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Ledger;

use DateTimeImmutable;
use Doctrine\Common\EventManager;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception as DbalException;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use Intakt\Core\Ledger\Contract\AppendResult;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventAppended;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Ledger\Contract\RecordedEvents;
use Intakt\Core\Ledger\Domain\EventRecord;
use Intakt\Core\Ledger\Infrastructure\AnnounceAfterCommit;
use Intakt\Core\Ledger\Infrastructure\AnnouncedLedger;
use Intakt\Core\Ledger\Infrastructure\AnnouncingConnection;
use Intakt\Core\Ledger\Infrastructure\DoctrineLedger;
use Intakt\Core\Ledger\Infrastructure\LedgerAnnouncements;
use Intakt\Core\Ledger\Infrastructure\RefuseChangesToStoredEvents;
use Intakt\Core\Ledger\Infrastructure\UtcDateTimeImmutableType;
use Intakt\Tests\Support\KernelTestCase;
use LogicException;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpKernel\Log\Logger;
use Symfony\Component\Uid\Uuid;

#[CoversClass(AnnouncedLedger::class)]
#[CoversClass(LedgerAnnouncements::class)]
#[CoversClass(AnnounceAfterCommit::class)]
#[CoversClass(AnnouncingConnection::class)]
#[CoversClass(LedgerEventAppended::class)]
#[UsesClass(DoctrineLedger::class)]
#[UsesClass(AppendResult::class)]
#[UsesClass(EventRecord::class)]
#[UsesClass(LedgerEvent::class)]
#[UsesClass(RecordedEvent::class)]
#[UsesClass(RecordedEvents::class)]
#[UsesClass(RefuseChangesToStoredEvents::class)]
#[UsesClass(UtcDateTimeImmutableType::class)]
final class AnnouncedLedgerTest extends KernelTestCase
{
    /**
     * @var list<RecordedEvent>
     */
    private array $announced = [];

    private Connection $connection;

    private EntityManager $manager;

    private Ledger $ledger;

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function savepointRollbacks(): iterable
    {
        yield 'plain' => ['SAVEPOINT sp', 'ROLLBACK TO SAVEPOINT sp'];
        yield 'quoted' => ['SAVEPOINT "say ""hi"""', 'ROLLBACK TO [say "hi"]'];
        yield 'commented' => ['SAVEPOINT sp', "/* undo */ ROLLBACK -- the work\nTO sp /* failed */"];
        yield 'upper case' => ['savepoint work', 'ROLLBACK TRANSACTION TO SAVEPOINT WORK'];
    }

    public function testAnEventAppendedOutsideATransactionIsAnnouncedAtOnceWithItsStoredIdAndTime(): void
    {
        $result = $this->ledger->append(new LedgerEvent(LedgerEventKind::OwnerAsked, '{"actor":"owner"}'));

        self::assertCount(1, $this->announced);
        self::assertSame($result->id?->toRfc4122(), $this->announced[0]->id->toRfc4122());
        self::assertSame('{"actor":"owner"}', $this->announced[0]->event->payload);
        $stored = iterator_to_array($this->ledger->readInOrder())[0];
        self::assertSame($stored->recordedAt->format('Y-m-d H:i:s.v'), $this->announced[0]->recordedAt->format('Y-m-d H:i:s.v'));
    }

    public function testAnEventAppendedInsideATransactionIsAnnouncedOnlyOnceTheTransactionCommits(): void
    {
        $this->connection->transactional(function (): void {
            $this->appendOne();
            self::assertSame([], $this->announced);
        });

        self::assertCount(1, $this->announced);
        $this->assertAnnouncedIsStored();
    }

    public function testEventsOfOneTransactionAreAnnouncedInLedgerOrder(): void
    {
        $this->connection->transactional(function (): void {
            $this->appendOne();
            $this->appendOne();
            $this->appendOne();
        });

        self::assertCount(3, $this->announced);
        $this->assertAnnouncedIsStored();
    }

    public function testAnEventAppendedInsideANestedTransactionWaitsForTheOutermostCommit(): void
    {
        $this->connection->transactional(function (): void {
            $this->connection->transactional(fn () => $this->appendOne());
            self::assertSame([], $this->announced);
        });

        self::assertCount(1, $this->announced);
        $this->assertAnnouncedIsStored();
    }

    public function testAnEventWhoseTransactionRollsBackIsNeverAnnounced(): void
    {
        try {
            $this->connection->transactional(function (): void {
                $this->appendOne();

                throw new LogicException('the work failed');
            });
        } catch (LogicException) {
            // As the ledger's transactional callers do, because the rolled-back record stays in the identity map.
            $this->manager->clear();
        }

        $this->appendOne();

        self::assertCount(1, $this->announced);
        $this->assertAnnouncedIsStored();
    }

    public function testAnEventOfANestedTransactionThatRollsBackIsNotAnnouncedWhenTheOuterOneCommits(): void
    {
        $this->connection->transactional(function (): void {
            $this->appendOne();
            try {
                $this->connection->transactional(function (): void {
                    $this->appendOne();

                    throw new LogicException('the inner work failed');
                });
            } catch (LogicException) {
                $this->manager->clear();
            }
        });

        self::assertCount(1, $this->announced);
        $this->assertAnnouncedIsStored();
    }

    #[DataProvider('savepointRollbacks')]
    public function testARollbackToASavepointAnnouncesExactlyTheEventsStillStored(string $savepoint, string $rollback): void
    {
        $this->connection->transactional(function () use ($savepoint, $rollback): void {
            $this->appendOne();
            $this->connection->executeStatement($savepoint);
            $this->appendOne();
            $this->connection->executeStatement($rollback);
            $this->manager->clear();
        });

        self::assertCount(1, $this->announced);
        $this->assertAnnouncedIsStored();
    }

    public function testSavepointsWhoseNamesDifferOnlyInCaseAnnounceWhatTheDatabaseKept(): void
    {
        $this->connection->transactional(function (): void {
            $this->connection->executeStatement('SAVEPOINT "Outer"');
            $this->appendOne();
            $this->connection->executeStatement('SAVEPOINT "outer"');
            $this->appendOne();
            $this->connection->executeStatement('ROLLBACK TO SAVEPOINT "Outer"');
            $this->manager->clear();
        });

        // SQLite takes the newest savepoint whose name matches ignoring case, so it keeps the first row.
        self::assertCount(1, $this->announced);
        $this->assertAnnouncedIsStored();
    }

    public function testARollbackPreparedBeforeAnAppendAndRunAfterItAnnouncesNothingItTookBack(): void
    {
        $this->connection->transactional(function (): void {
            $this->connection->executeStatement('SAVEPOINT sp');
            $rollback = $this->connection->prepare('ROLLBACK TO SAVEPOINT sp');
            $this->appendOne();
            $rollback->executeStatement();
            $this->manager->clear();
        });

        self::assertSame([], $this->announced);
        $this->assertAnnouncedIsStored();
    }

    public function testAPreparedRollbackRunTwiceWithAnAppendBetweenAnnouncesNothingItTookBack(): void
    {
        $this->connection->transactional(function (): void {
            $this->appendOne();
            $this->connection->executeStatement('SAVEPOINT sp');
            $rollback = $this->connection->prepare('ROLLBACK TO SAVEPOINT sp');
            $this->appendOne();
            $rollback->executeStatement();
            $this->manager->clear();
            $this->appendOne();
            $rollback->executeStatement();
            $this->manager->clear();
        });

        self::assertCount(1, $this->announced);
        $this->assertAnnouncedIsStored();
    }

    public function testAnEventOfAReleasedSavepointIsAnnouncedWithTheOuterCommit(): void
    {
        $this->connection->transactional(function (): void {
            $this->connection->executeStatement('SAVEPOINT work');
            $this->appendOne();
            $this->connection->executeStatement('RELEASE work');
            self::assertSame([], $this->announced);
        });

        self::assertCount(1, $this->announced);
        $this->assertAnnouncedIsStored();
    }

    public function testACommitTheDatabaseRefusesAnnouncesNothingItHeld(): void
    {
        $this->connection->executeStatement('PRAGMA foreign_keys = ON');
        $this->connection->executeStatement('CREATE TABLE parent (id INTEGER PRIMARY KEY)');
        $this->connection->executeStatement('CREATE TABLE child (parent_id INTEGER REFERENCES parent (id) DEFERRABLE INITIALLY DEFERRED)');
        $this->connection->beginTransaction();
        $this->appendOne();
        $this->connection->executeStatement('INSERT INTO child (parent_id) VALUES (1)');

        try {
            $this->connection->commit();
            self::fail('The refused commit was not reported.');
        } catch (DbalException) {
            // SQLite keeps the transaction open after refusing its commit.
            $native = $this->connection->getNativeConnection();
            self::assertInstanceOf(PDO::class, $native);
            $native->rollBack();
        }

        self::assertSame([], $this->announced);
        $this->assertAnnouncedIsStored();
    }

    public function testTheNextEventAfterARefusedCommitIsAnnouncedAgain(): void
    {
        $this->connection->executeStatement('PRAGMA foreign_keys = ON');
        $this->connection->executeStatement('CREATE TABLE parent (id INTEGER PRIMARY KEY)');
        $this->connection->executeStatement('CREATE TABLE child (parent_id INTEGER REFERENCES parent (id) DEFERRABLE INITIALLY DEFERRED)');
        $this->connection->beginTransaction();
        $this->connection->executeStatement('INSERT INTO child (parent_id) VALUES (1)');

        try {
            $this->connection->commit();
        } catch (DbalException) {
            $native = $this->connection->getNativeConnection();
            self::assertInstanceOf(PDO::class, $native);
            $native->rollBack();
        }
        $this->appendOne();

        self::assertCount(1, $this->announced);
        $this->assertAnnouncedIsStored();
    }

    public function testAFailedReadBeforeTheCommitAnnouncesNothingLogsAWarningAndStillCommits(): void
    {
        $log = fopen('php://memory', 'w+');
        self::assertIsResource($log);
        $announcements = $this->announcements(new Logger('warning', $log));
        $configuration = new Configuration();
        $configuration->setMiddlewares([new AnnounceAfterCommit($announcements)]);
        // No ledger table, so the read before the commit fails.
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $configuration);
        $connection->executeStatement('CREATE TABLE work (done INTEGER)');

        $connection->transactional(static function (Connection $connection) use ($announcements): void {
            $connection->executeStatement('INSERT INTO work (done) VALUES (1)');
            $announcements->announce(new LedgerEventAppended(new RecordedEvent(Uuid::v7(), new LedgerEvent(LedgerEventKind::OwnerAsked, '{}'), new DateTimeImmutable('2026-11-28 12:00:00'))));
        });

        self::assertSame([], $this->announced);
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM work'));
        rewind($log);
        self::assertStringContainsString('[warning] The stored ledger events could not be read before the commit, so none of them was announced.', (string) stream_get_contents($log));
    }

    public function testTheNewestEventOfAKindAboutASubjectIsReadThroughTheAnnouncedLedger(): void
    {
        $older = $this->ledger->append(new LedgerEvent(LedgerEventKind::ReviewerStarted, '{"n":1}', 'r1'));
        $newer = $this->ledger->append(new LedgerEvent(LedgerEventKind::ReviewerStarted, '{"n":2}', 'r1'));

        self::assertTrue($older->succeeded());
        self::assertSame($newer->id?->toRfc4122(), $this->ledger->newestOfKindAbout(LedgerEventKind::ReviewerStarted, 'r1')?->id->toRfc4122());
    }

    public function testAFailedAppendAnnouncesNothing(): void
    {
        $refusing = self::createStub(Ledger::class);
        $refusing->method('append')->willReturn(AppendResult::failed('disk full'));
        $ledger = new AnnouncedLedger($refusing, $this->announcements(), new MockClock());

        self::assertFalse($ledger->append(new LedgerEvent(LedgerEventKind::OwnerAsked, '{}'))->succeeded());

        self::assertSame([], $this->announced);
    }

    public function testAnIdWithoutATimeIsAnnouncedAtTheClocksMoment(): void
    {
        $ledger = self::createStub(Ledger::class);
        $ledger->method('append')->willReturn(AppendResult::appended(Uuid::v4()));

        $result = new AnnouncedLedger($ledger, $this->announcements(), new MockClock('2026-11-28 10:00:00', 'Europe/Berlin'))->append(new LedgerEvent(LedgerEventKind::OwnerAsked, '{}'));

        self::assertTrue($result->succeeded());
        self::assertSame('2026-11-28T09:00:00+00:00', $this->announced[0]->recordedAt->format(DATE_ATOM));
    }

    public function testTheApplicationLedgerAnnouncesAndItsDefaultConnectionHoldsAnnouncementsUntilCommit(): void
    {
        $container = self::getContainer();

        self::assertInstanceOf(AnnouncedLedger::class, $container->get(Ledger::class));
        $connection = $container->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(Connection::class, $connection);
        self::assertNotSame([], array_filter($connection->getConfiguration()->getMiddlewares(), static fn (object $middleware): bool => $middleware instanceof AnnounceAfterCommit));
    }

    protected function setUp(): void
    {
        $announcements = $this->announcements();
        $configuration = new Configuration();
        $configuration->setMiddlewares([new AnnounceAfterCommit($announcements)]);
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $configuration);

        $original = self::getContainer()->get('doctrine');
        self::assertInstanceOf(ManagerRegistry::class, $original);
        $defaultManager = $original->getManager();
        self::assertInstanceOf(EntityManagerInterface::class, $defaultManager);
        $events = $defaultManager->getEventManager();
        self::assertInstanceOf(EventManager::class, $events);
        $this->manager = new EntityManager($this->connection, $defaultManager->getConfiguration(), $events);
        new SchemaTool($this->manager)->createSchema($this->manager->getMetadataFactory()->getAllMetadata());

        $registry = self::createStub(ManagerRegistry::class);
        $registry->method('getManager')->willReturn($this->manager);
        $this->ledger = new AnnouncedLedger(new DoctrineLedger($registry, new MockClock('2026-11-28 12:00:00')), $announcements, new MockClock());
    }

    private function announcements(LoggerInterface $logger = new NullLogger()): LedgerAnnouncements
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(LedgerEventAppended::class, function (LedgerEventAppended $appended): void {
            $this->announced[] = $appended->recorded;
        });

        return new LedgerAnnouncements($dispatcher, $logger);
    }

    // Every case ends here: the page may only ever show what the ledger stores, in the ledger's order.
    private function assertAnnouncedIsStored(): void
    {
        $this->manager->clear();

        self::assertSame(
            array_map(static fn (RecordedEvent $stored): string => $stored->id->toRfc4122(), iterator_to_array($this->ledger->readInOrder(), false)),
            array_map(static fn (RecordedEvent $announced): string => $announced->id->toRfc4122(), $this->announced),
        );
    }

    private function appendOne(): void
    {
        self::assertTrue($this->ledger->append(new LedgerEvent(LedgerEventKind::OwnerAsked, '{}'))->succeeded());
    }
}
