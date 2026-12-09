<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Budget\Infrastructure;

use DateTimeImmutable;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Budget\Contract\OwnerNoticesChanged;
use Intakt\Core\Budget\Contract\Usage;
use Intakt\Core\Budget\Contract\UsageWindow;
use Intakt\Core\Budget\Contract\WindowReading;
use Intakt\Core\Budget\Domain\OutageNoticeRecord;
use Intakt\Core\Budget\Domain\UsageReadingsStayedAway;
use Intakt\Core\Budget\Domain\WindowReadingRecord;
use Intakt\Core\Budget\Infrastructure\AccountReadingLock;
use Intakt\Core\Budget\Infrastructure\DoctrineOutageNotices;
use Intakt\Core\Budget\Infrastructure\DoctrineOwnerNotices;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

#[Group('persistence')]
#[CoversClass(DoctrineOutageNotices::class)]
#[CoversClass(OutageNoticeRecord::class)]
#[UsesClass(AccountReadingLock::class)]
#[UsesClass(UsageReadingsStayedAway::class)]
#[UsesClass(Account::class)]
#[UsesClass(OwnerNoticesChanged::class)]
#[UsesClass(DoctrineOwnerNotices::class)]
#[UsesClass(Usage::class)]
#[UsesClass(WindowReading::class)]
#[UsesClass(WindowReadingRecord::class)]
final class DoctrineOutageNoticesTest extends KernelTestCase
{
    private EntityManagerInterface $entities;
    private LockFactory $locks;
    private DateTimeImmutable $lastReading;
    private EventDispatcher $events;

    // A listener reads the notices again, so it must hear only once the notice is committed and visible to every reader.
    public function testANewNoticeTellsListenersAfterItIsStored(): void
    {
        $heard = [];
        $this->events->addListener(OwnerNoticesChanged::class, function () use (&$heard): void {
            $heard[] = [$this->entities->getConnection()->isTransactionActive(), $this->entities->getRepository(OutageNoticeRecord::class)->count()];
        });

        $this->noticesTelling(1)->noticeOnce($this->outageOf($this->claude('main'), $this->lastReading));

        self::assertSame([[false, 1]], $heard);
    }

    // A listener renders and publishes a page, so a slow hub must not keep a start waiting on the account's locks.
    public function testListenersHearOnlyOnceTheAccountsLocksAreReleased(): void
    {
        $account = $this->claude('main');
        $free = [];
        $this->events->addListener(OwnerNoticesChanged::class, function () use (&$free, $account): void {
            foreach ([new AccountReadingLock($this->locks)->of($account), $this->locks->createLock('budget-outage-notice-'.$account->key())] as $lock) {
                $free[] = $lock->acquire(false);
                $lock->release();
            }
        });

        $this->noticesTelling(1)->noticeOnce($this->outageOf($account, $this->lastReading));

        self::assertSame([true, true], $free);
    }

    public function testAnOutageAlreadyNoticedTellsNoListenerAgain(): void
    {
        $this->noticesTelling(1)->noticeOnce($this->outageOf($this->claude('main'), $this->lastReading));
        $heard = 0;
        $this->events->addListener(OwnerNoticesChanged::class, static function () use (&$heard): void {
            ++$heard;
        });

        $this->noticesTelling(0)->noticeOnce($this->outageOf($this->claude('main'), $this->lastReading));

        self::assertSame(0, $heard);
    }

    public function testANoticeStoredInsideACallersTransactionTellsNoListener(): void
    {
        $heard = 0;
        $this->events->addListener(OwnerNoticesChanged::class, static function () use (&$heard): void {
            ++$heard;
        });
        $connection = $this->entities->getConnection();
        $connection->beginTransaction();

        try {
            $this->noticesTelling(1)->noticeOnce($this->outageOf($this->claude('main'), $this->lastReading));
        } finally {
            $connection->rollBack();
        }

        self::assertSame(0, $heard);
    }

    // The look for a reading since then runs after the row is stored, so its failure must not keep the stored notice from the listeners: a retry finds the row and stays silent.
    public function testANoticeStoredBeforeTheLookForAReadingFailsTellsListenersOnce(): void
    {
        $heard = 0;
        $this->events->addListener(OwnerNoticesChanged::class, static function () use (&$heard): void {
            ++$heard;
        });
        $notices = $this->noticesTelling(1);
        $outage = $this->outageOf($this->claude('main'), $this->lastReading);
        $connection = $this->entities->getConnection();
        $table = $this->entities->getClassMetadata(WindowReadingRecord::class)->getTableName();
        $failed = false;
        $connection->executeStatement("ALTER TABLE {$table} RENAME TO unread_{$table}");
        try {
            $notices->noticeOnce($outage);
        } catch (TableNotFoundException) {
            $failed = true;
        } finally {
            $connection->executeStatement("ALTER TABLE unread_{$table} RENAME TO {$table}");
        }

        $notices->noticeOnce($outage);

        self::assertTrue($failed);
        self::assertSame(1, $heard);
    }

    // A notice with no end that a later reading already took off the list is from before the column, and measured-use.md keeps it out of the handled list for good.
    public function testADelayedDuplicateLeavesANoticeFromBeforeTheEndColumnOutOfTheHandledList(): void
    {
        $heard = 0;
        $this->events->addListener(OwnerNoticesChanged::class, static function () use (&$heard): void {
            ++$heard;
        });
        $account = $this->claude('main');
        $recovered = $this->lastReading->modify('+4 hours');
        $this->entities->persist(new OutageNoticeRecord($account, $this->lastReading, $this->lastReading->modify('+3 hours')));
        $this->entities->persist(new WindowReadingRecord(new WindowReading($account, UsageWindow::FiveHour, new Usage(10.0, null)), $recovered));
        $this->entities->flush();
        $this->entities->clear();

        $this->noticesTelling(0)->noticeOnce($this->outageOf($account, $this->lastReading));

        self::assertSame([], new DoctrineOwnerNotices($this->entities, new MockClock($recovered))->endedOnTheDayOf($recovered));
        self::assertSame(1, $this->entities->getRepository(OutageNoticeRecord::class)->count(['endedAt' => null]));
        self::assertSame(0, $heard);
    }

    public function testAnOutageIsNoticedToTheOwnerOnce(): void
    {
        $notices = $this->noticesTelling(1);

        $notices->noticeOnce($this->outageOf($this->claude('main'), $this->lastReading));
        $notices->noticeOnce($this->outageOf($this->claude('main'), $this->lastReading));
    }

    public function testTheNoticeNamesTheAccountAndTheLastReading(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning')->with(self::anything(), ['account' => 'claude_code.main', 'since' => '2026-11-02T08:00:00+00:00']);

        new DoctrineOutageNotices($this->entities, $this->locks, $logger, new AccountReadingLock($this->locks), $this->events)->noticeOnce($this->outageOf($this->claude('main'), $this->lastReading));
    }

    public function testAWarningThatFailedIsTriedAgain(): void
    {
        $attempts = 0;
        $logger = self::createStub(LoggerInterface::class);
        $logger->method('warning')->willReturnCallback(static function () use (&$attempts): void {
            if (1 === ++$attempts) {
                throw new RuntimeException('The warning could not be written.');
            }
        });
        $notices = new DoctrineOutageNotices($this->entities, $this->locks, $logger, new AccountReadingLock($this->locks), $this->events);

        try {
            $notices->noticeOnce($this->outageOf($this->claude('main'), $this->lastReading));
        } catch (RuntimeException) {
        }
        $notices->noticeOnce($this->outageOf($this->claude('main'), $this->lastReading));

        self::assertSame(2, $attempts);
    }

    public function testAnotherWorkerDoesNotNoticeAnOutageAlreadyNoticed(): void
    {
        $this->noticesTelling(1)->noticeOnce($this->outageOf($this->claude('main'), $this->lastReading));

        $this->noticesTelling(0)->noticeOnce($this->outageOf($this->claude('main'), $this->lastReading));
    }

    public function testAWorkerThatFindsTheNoticeLockTakenLeavesTheNoticeToItsHolder(): void
    {
        $held = $this->locks->createLock('budget-outage-notice-claude_code.main');
        self::assertTrue($held->acquire(false));

        $this->noticesTelling(0)->noticeOnce($this->outageOf($this->claude('main'), $this->lastReading));
        $held->release();
        $this->noticesTelling(1)->noticeOnce($this->outageOf($this->claude('main'), $this->lastReading));
    }

    public function testANewOutageAfterANewReadingIsNoticedAgain(): void
    {
        $notices = $this->noticesTelling(2);

        $notices->noticeOnce($this->outageOf($this->claude('main'), $this->lastReading));
        $notices->noticeOnce($this->outageOf($this->claude('main'), $this->lastReading->modify('+1 hour')));
    }

    public function testAnOutageOfAnotherAccountIsNoticedOnItsOwn(): void
    {
        $notices = $this->noticesTelling(3);

        $notices->noticeOnce($this->outageOf($this->claude('main'), $this->lastReading));
        $notices->noticeOnce($this->outageOf($this->claude('team'), $this->lastReading));
        $notices->noticeOnce($this->outageOf(new Account(Provider::Anthropic, 'main'), $this->lastReading));
    }

    protected function setUp(): void
    {
        $entities = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entities);
        $this->entities = $entities;
        EmptyDatabase::rowsIn(self::getContainer());
        $this->locks = new LockFactory(new InMemoryStore());
        $this->lastReading = new MockClock('2026-11-02 08:00:00 UTC')->now();
        $this->events = new EventDispatcher();
    }

    private function noticesTelling(int $times): DoctrineOutageNotices
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->exactly($times))->method('warning');

        return new DoctrineOutageNotices($this->entities, $this->locks, $logger, new AccountReadingLock($this->locks), $this->events);
    }

    private function claude(string $name): Account
    {
        return new Account(Provider::ClaudeCode, $name);
    }

    private function outageOf(Account $account, DateTimeImmutable $lastReadingAt): UsageReadingsStayedAway
    {
        return new UsageReadingsStayedAway($account, $lastReadingAt, $lastReadingAt->modify('+4 hours'));
    }
}
