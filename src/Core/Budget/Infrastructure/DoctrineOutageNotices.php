<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Infrastructure;

use Closure;
use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Budget\Contract\OwnerNoticesChanged;
use Intakt\Core\Budget\Domain\OutageNoticeRecord;
use Intakt\Core\Budget\Domain\UsageReadingsStayedAway;
use Intakt\Core\Budget\Domain\WindowReadingRecord;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\SharedLockInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

// A log line, because notices reach the owner through Plugin/Notifier only with plan T67; the row keeps it to once.
final readonly class DoctrineOutageNotices
{
    public function __construct(
        private EntityManagerInterface $entities,
        private LockFactory $locks,
        private LoggerInterface $logger,
        private AccountReadingLock $accountLock,
        private EventDispatcherInterface $events,
    ) {
    }

    #[AsEventListener]
    public function noticeOnce(UsageReadingsStayedAway $outage): void
    {
        // Not waiting, because a worker that holds the lock is noticing this account's outage right now, and a start must not wait for it.
        $lock = $this->locks->createLock('budget-outage-notice-'.$outage->account->key());
        if (!$lock->acquire(false)) {
            return;
        }

        $stored = 0;
        try {
            $this->noticeAndRelease($lock, $outage, static function () use (&$stored): void {
                ++$stored;
            });
        } finally {
            // Also after a failure that came once the row was stored, because a retry finds the row and stays silent. After both locks are released, because a listener renders and publishes a page, and a slow hub must not hold up a start waiting on this account.
            if ($stored > 0) {
                $this->announceUnlessACallerOwnsTheCommit();
            }
        }
    }

    /** @param Closure(): void $onStored */
    private function noticeAndRelease(SharedLockInterface $lock, UsageReadingsStayedAway $outage, Closure $onStored): void
    {
        try {
            $this->noticeWhileNoReadingIsCommitting($outage, $onStored);
        } finally {
            $lock->release();
        }
    }

    // Waiting, because a reading holds the lock only while it commits; the last look then runs either before the reading's update, which ends the notice, or after its commit, which the look sees.
    /** @param Closure(): void $onStored */
    private function noticeWhileNoReadingIsCommitting(UsageReadingsStayedAway $outage, Closure $onStored): void
    {
        $this->accountLock->around($outage->account, function () use ($outage, $onStored): void {
            $this->noticeUnlessNoticed($outage, $onStored);
        });
    }

    // The warning goes before the row, because a warning that failed must be tried again, and a crash between the two costs at most a repeated warning.
    /** @param Closure(): void $onStored */
    private function noticeUnlessNoticed(UsageReadingsStayedAway $outage, Closure $onStored): void
    {
        if ($this->wasNoticed($outage)) {
            return;
        }

        $this->logger->warning('No usage of account {account} has been read since {since}, so only one call at a time runs on it.', [
            'account' => $outage->account->key(),
            'since' => $outage->lastReadingAt->format(DateTimeInterface::ATOM),
        ]);
        $notice = new OutageNoticeRecord($outage->account, $outage->lastReadingAt, $outage->seenAt);
        $this->entities->persist($notice);
        $this->entities->flush();
        $onStored();
        $this->endIfReadSince($notice);
    }

    // Inside a caller's transaction nothing is committed yet, and its rollback would erase a notice a listener already heard of; the one such caller, the budget replay, always rolls back.
    private function announceUnlessACallerOwnsTheCommit(): void
    {
        if ($this->entities->getConnection()->isTransactionActive()) {
            return;
        }

        $this->events->dispatch(new OwnerNoticesChanged());
    }

    private function wasNoticed(UsageReadingsStayedAway $outage): bool
    {
        return null !== $this->entities->getRepository(OutageNoticeRecord::class)->findOneBy([
            'provider' => $outage->account->provider,
            'account' => $outage->account->name,
            'lastReadingAt' => $outage->lastReadingAt,
        ]);
    }

    // A reading committed before this row was stored found no row to end, so the notice is ended by it here; the look repeats until no earlier reading appears, because a reading inside a caller's transaction takes no account lock and may commit between the look and the update, while one stored after the last look finds the ended row itself.
    private function endIfReadSince(OutageNoticeRecord $notice): void
    {
        $ended = null;
        while (($earliest = $this->earliestReadingSince($notice)) instanceof DateTimeImmutable && (!$ended instanceof DateTimeImmutable || $earliest < $ended)) {
            $this->endWith($notice, $earliest);
            $ended = $earliest;
        }
    }

    private function earliestReadingSince(OutageNoticeRecord $notice): ?DateTimeImmutable
    {
        /** @var list<WindowReadingRecord> $later */
        $later = $this->entities->createQueryBuilder()
            ->select('reading')
            ->from(WindowReadingRecord::class, 'reading')
            ->where('reading.provider = :provider')
            ->andWhere('reading.account = :account')
            ->andWhere('reading.takenAt > :lastReadingAt')
            ->orderBy('reading.takenAt', 'ASC')
            ->setParameter('provider', $notice->provider)
            ->setParameter('account', $notice->account)
            ->setParameter('lastReadingAt', $notice->lastReadingAt, 'utc_datetime_immutable')
            ->setMaxResults(1)
            ->getQuery()
            ->getResult();

        return [] === $later ? null : $later[0]->takenAt;
    }

    // One statement past the entity, because a reading may end the same row at once, and the earlier reading wins.
    private function endWith(OutageNoticeRecord $notice, DateTimeImmutable $takenAt): void
    {
        $this->entities->createQueryBuilder()
            ->update(OutageNoticeRecord::class, 'notice')
            ->set('notice.endedAt', ':takenAt')
            ->where('notice.position = :position')
            ->andWhere('notice.endedAt IS NULL OR notice.endedAt > :takenAt')
            ->setParameter('takenAt', $takenAt, 'utc_datetime_immutable')
            ->setParameter('position', $notice->position)
            ->getQuery()
            ->execute();
    }
}
