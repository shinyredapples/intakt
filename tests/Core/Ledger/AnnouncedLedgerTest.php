<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Ledger;

use DateTimeImmutable;
use Doctrine\Common\EventManager;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\AbstractException;
use Doctrine\DBAL\Driver\Connection as DriverConnection;
use Doctrine\DBAL\DriverManager;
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
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\EventDispatcher\EventDispatcher;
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
    }

    public function testAnEventAppendedInsideANestedTransactionWaitsForTheOutermostCommit(): void
    {
        $this->connection->transactional(function (): void {
            $this->connection->transactional(fn () => $this->appendOne());
            self::assertSame([], $this->announced);
        });

        self::assertCount(1, $this->announced);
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
        self::assertCount(1, iterator_to_array($this->ledger->readInOrder()));
    }

    public function testAnEventOfANestedTransactionThatRollsBackIsNotAnnouncedWhenTheOuterOneCommits(): void
    {
        $this->connection->transactional(function (): void {
            try {
                $this->connection->transactional(function (): void {
                    $this->appendOne();

                    throw new LogicException('the inner work failed');
                });
            } catch (LogicException) {
                $this->manager->clear();
            }
        });

        self::assertSame(0, $this->storedCount());
        self::assertSame([], $this->announced);
    }

    public function testTheOuterTransactionsEventsAreStillAnnouncedAfterANestedOneRollsBack(): void
    {
        $kept = $this->connection->transactional(function (): string {
            $kept = $this->ledger->append(new LedgerEvent(LedgerEventKind::OwnerAsked, '{}'))->id?->toRfc4122() ?? '';
            $this->connection->beginTransaction();
            $this->appendOne();
            $this->connection->rollBack();

            return $kept;
        });

        self::assertSame([$kept], array_map(static fn (RecordedEvent $recorded): string => $recorded->id->toRfc4122(), $this->announced));
        self::assertSame(1, $this->storedCount());
    }

    public function testAnEventAppendedAfterASavepointWasRolledBackToIsAnnouncedWithTheCommit(): void
    {
        $this->connection->transactional(function (): void {
            $this->connection->executeStatement('SAVEPOINT before_work');
            $this->appendOne();
            $this->connection->executeStatement('rollback transaction to before_work');
            $this->manager->clear();
            $this->appendOne();
        });

        self::assertCount(1, $this->announced);
        self::assertSame(1, $this->storedCount());
    }

    public function testAnEventAppendedAfterASavepointWithAQuotedNameIsNotAnnouncedOnceItWasRolledBackTo(): void
    {
        $this->connection->transactional(function (): void {
            foreach (['"quoted-name"', '"say ""hi"""', '"it\'\'s"', '[bracketed name]', '`back-ticked`', "'single-quoted'", 'naïve'] as $name) {
                $this->connection->executeStatement('SAVEPOINT '.$name);
                $this->appendOne();
                $this->connection->executeStatement('ROLLBACK TO SAVEPOINT '.$name);
                $this->connection->executeStatement('RELEASE SAVEPOINT '.$name);
                $this->manager->clear();
            }
        });

        self::assertSame(0, $this->storedCount());
        self::assertSame([], $this->announced);
    }

    public function testASavepointIsFoundByItsNameWhicheverWayTheNameIsQuoted(): void
    {
        $this->connection->transactional(function (): void {
            $this->connection->executeStatement('SAVEPOINT "say ""hi"""');
            $this->appendOne();
            $this->connection->executeStatement('ROLLBACK TO SAVEPOINT [say "hi"]');
            $this->manager->clear();
            $this->connection->executeStatement('SAVEPOINT "it\'\'s"');
            $this->appendOne();
            $this->connection->executeStatement('ROLLBACK TO SAVEPOINT `it\'\'s`');
            $this->manager->clear();
        });

        self::assertSame(0, $this->storedCount());
        self::assertSame([], $this->announced);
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
    }

    public function testARollbackToASavepointFollowedByACommentStillTakesBackTheEventsHeldSinceIt(): void
    {
        $this->connection->transactional(function (): void {
            foreach (['ROLLBACK TO SAVEPOINT sp -- undo', "ROLLBACK TO sp /* undo */\n", '/* undo */ ROLLBACK TO "sp"', "ROLLBACK -- undo\nTO sp"] as $rollback) {
                $this->connection->executeStatement('SAVEPOINT sp');
                $this->appendOne();
                $this->connection->executeStatement($rollback);
                $this->connection->executeStatement('RELEASE sp');
                $this->manager->clear();
            }
        });

        self::assertSame(0, $this->storedCount());
        self::assertSame([], $this->announced);
    }

    public function testASavepointStatementThatCannotBeReadDropsEveryEventHeldSoFar(): void
    {
        $this->connection->transactional(function (): void {
            $this->connection->executeStatement('SAVEPOINT sp');
            $this->appendOne();
            $this->connection->executeStatement('ROLLBACK TO sp; SELECT 1');
            $this->manager->clear();
        });

        self::assertSame(0, $this->storedCount());
        self::assertSame([], $this->announced);
    }

    public function testAStatementThatNamesASavepointOnlyInsideTextOrACommentKeepsTheHeldEvents(): void
    {
        $this->connection->transactional(function (): void {
            $this->appendOne();
            $this->connection->executeStatement("SELECT 'rollback to sp', \"release\" FROM (SELECT 1 AS \"release\") -- savepoint");
        });

        self::assertCount(1, $this->announced);
    }

    public function testARollbackToASavepointSentAsAQueryTakesBackTheEventsHeldSinceIt(): void
    {
        $this->connection->transactional(function (): void {
            $this->connection->executeStatement('SAVEPOINT sp');
            $this->appendOne();
            $this->connection->executeQuery('ROLLBACK TO SAVEPOINT sp')->free();
            $this->manager->clear();
        });

        self::assertSame(0, $this->storedCount());
        self::assertSame([], $this->announced);
    }

    public function testARollbackToAQuotedNameAlsoTakesBackANewerSavepointWhoseNameDiffersOnlyInCase(): void
    {
        $driverConnection = self::createStub(DriverConnection::class);
        $driverConnection->method('exec')->willReturn(0);
        $announcements = $this->announcements();
        $connection = new AnnouncingConnection($driverConnection, $announcements);
        $connection->beginTransaction();
        $connection->exec('SAVEPOINT "Outer"');
        $announcements->announce($this->appended());
        $connection->exec('SAVEPOINT "outer"');
        $connection->exec('ROLLBACK TO SAVEPOINT "Outer"');
        $connection->commit();

        self::assertSame([], $this->announced);
    }

    public function testARollbackToTheNewerOfTwoNamesThatDifferOnlyInCaseKeepsTheOlderSavepointsEvents(): void
    {
        $driverConnection = self::createStub(DriverConnection::class);
        $driverConnection->method('exec')->willReturn(0);
        $announcements = $this->announcements();
        $connection = new AnnouncingConnection($driverConnection, $announcements);
        $connection->beginTransaction();
        $connection->exec('SAVEPOINT "Outer"');
        $announcements->announce($kept = $this->appended());
        $connection->exec('SAVEPOINT "outer"');
        $announcements->announce($this->appended());
        $connection->exec('ROLLBACK TO SAVEPOINT "outer"');
        $connection->commit();

        self::assertSame([$kept->recorded], $this->announced);
    }

    public function testABareSavepointNameIsFoundWhicheverCaseTheRollbackWritesIt(): void
    {
        $this->connection->transactional(function (): void {
            $this->appendOne();
            $this->connection->executeStatement('SAVEPOINT Work');
            $this->appendOne();
            $this->connection->executeStatement('ROLLBACK TO work');
            $this->manager->clear();
        });

        self::assertCount(1, $this->announced);
        self::assertSame(1, $this->storedCount());
    }

    public function testACommitTheDatabaseRefusesAnnouncesNothingItHeldAndLeavesTheTransactionClosed(): void
    {
        $driverConnection = self::createStub(DriverConnection::class);
        $driverConnection->method('commit')->willThrowException(new class('the disk is full') extends AbstractException {});
        $announcements = $this->announcements();
        $connection = new AnnouncingConnection($driverConnection, $announcements);
        $connection->beginTransaction();
        $announcements->announce($this->appended());

        try {
            $connection->commit();
            self::fail('The refused commit was not reported.');
        } catch (AbstractException) {
        }

        self::assertSame([], $this->announced);
        $announcements->announce($this->appended());
        self::assertCount(1, $this->announced);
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

    private function announcements(): LedgerAnnouncements
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(LedgerEventAppended::class, function (LedgerEventAppended $appended): void {
            $this->announced[] = $appended->recorded;
        });

        return new LedgerAnnouncements($dispatcher);
    }

    private function appended(): LedgerEventAppended
    {
        return new LedgerEventAppended(new RecordedEvent(Uuid::v7(), new LedgerEvent(LedgerEventKind::OwnerAsked, '{}'), new DateTimeImmutable('2026-11-28 12:00:00')));
    }

    private function storedCount(): int
    {
        $this->manager->clear();

        return count(iterator_to_array($this->ledger->readInOrder()));
    }

    private function appendOne(): void
    {
        self::assertTrue($this->ledger->append(new LedgerEvent(LedgerEventKind::OwnerAsked, '{}'))->succeeded());
    }
}
