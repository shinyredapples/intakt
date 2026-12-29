<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\UseCase\WatchPullRequests;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception;
use Intakt\Core\Lanes\Contract\ClosedChangeCleanup;
use Intakt\Core\Lanes\Contract\ReviewLaneQueue;
use Intakt\Core\Merge\Contract\LandingNotChanged;
use Intakt\Core\Platform\Contract\SqliteWriteLock;
use Intakt\Core\Watcher\Contract\ListedHeadsChanged;
use Intakt\Core\Watcher\Contract\ListingInProgress;
use Intakt\Core\Watcher\Infrastructure\ReviewSlots;
use Intakt\Core\Watcher\UseCase\FindChangedPullRequests\FindChangedPullRequests;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Plugin\Forge\Contract\OpenChangeListing;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

final readonly class ChangedHeads
{
    public function __construct(
        private FindChangedPullRequests $find,
        private PendingHeads $pending,
        private WatcherLedger $ledger,
        private Connection $connection,
        private ChangesHandedToIntakt $handedToIntakt,
        private ReviewLaneQueue $reviewLane,
        private ClosedChangeCleanup $closedHeads,
        private ReviewSlots $slots,
        private StartedRounds $rounds,
        private ClockInterface $clock,
        private LoggerInterface $logger = new NullLogger(),
        private EventDispatcherInterface $events = new EventDispatcher(),
    ) {
    }

    // One transaction with the listing's record, because a listing recorded as seen names those pull requests never again, so they must be recognized and queued or the record undone; committed under the listing's lock, because an overlapping tick would otherwise read the ledger before this one's handed-to-Intakt lines and append them again.
    /**
     * @throws ListingInProgress
     * @throws ForgeRateLimited
     */
    public function enqueue(string $project): void
    {
        $this->find->whileListing($project, function () use ($project): void {
            $began = $this->clock->now();
            // Fetched before the transaction, because the forge call is a network round trip and the transaction holds the write lock on SQLite.
            $listing = $this->find->fetchListing($project);
            try {
                $changed = $this->connection->transactional(fn (): bool => $this->recordListing($project, $listing, $began));
            } catch (LandingNotChanged) {
                // Retry the listing next tick because a landing release failed.
                return;
            }

            // Announce only durable changes so listeners cannot see a rollback.
            if ($changed) {
                $this->events->dispatch(new ListedHeadsChanged());
            }

            // After the commit, because the lane's queue must run outside a caller's transaction; still under the listing's lock, because an overlapping tick that listed a newer head must not queue it before this tick queues the older one.
            $this->queueInTheReviewLane($project);
        });
    }

    // The write lock is taken before the first read in this transaction (the seen rows and the ledger are read, then written), because SQLite waits out another writer only before a transaction has read; the forge listing is already fetched, so the lock is not held over the network.
    private function recordListing(string $project, OpenChangeListing $listing, DateTimeImmutable $began): bool
    {
        SqliteWriteLock::takeFirst($this->connection, 'watcher_seen_change', 'queued_head');
        $before = $this->find->openOf($project);
        $recorded = $this->find->recordListing($project, $listing);
        $this->find->markListed($project, $began);
        $open = $this->find->openOf($project);
        // Release before commit so a worker cannot hand off a known closure.
        $preparedMerges = $this->reviewLane->releaseClosed($project, $open);
        // Every open pull request, not only the changed ones, because one listed before its opening record was written may never change again.
        $this->handedToIntakt->recognizeAmong($project, $open);
        // A landing turn's clean merge of main keeps the approved head's verdicts, so it is no new head to wait on, review or judge the old round stale against.
        $newHeads = $this->without($recorded->changed, $preparedMerges);
        $this->find->leaveToLanding($project, $this->without($recorded->changed, $newHeads));
        $this->pending->enqueue($project, $newHeads);
        $forgotten = $this->pending->forgetClosed($project);
        $this->restoreStuck($project, $open, $listing);
        $this->recordForgotten($project, $this->closedOnce($forgotten, $recorded->closed));
        // Over every open pull request, not only the ones without a seen row before this listing, because the release before records a reopened pull request's seen row without the line (after a rollback), and an unchanged listing records no rows at all; the board reads the line to undo a close, and a reopening at the same head starts no round that would.
        $this->ledger->reopenedAmong($project, $open);
        // From every open pull request the listing names, not only the pending heads it forgot, because a head whose round started has no pending row but may still hold a review lane entry; the forgotten heads too, because the watcher's offer may have queued one while this listing waited for its pending row.
        $this->closedHeads->forgetClosed($project, $this->idsOf($open), $this->idsOf($forgotten));
        // A closed or merged pull request's round is abandoned, so its review slot is free once this listing commits.
        $this->slots->endClosed($project, $this->idsOf($open));

        return $this->headsMoved($before, $recorded->changed);
    }

    /**
     * @param list<OpenChange> $changed
     * @param list<OpenChange> $left
     *
     * @return list<OpenChange>
     */
    private function without(array $changed, array $left): array
    {
        return array_values(array_filter($changed, static fn (OpenChange $head): bool => !array_any($left, static fn (OpenChange $merge): bool => $merge->id->value === $head->id->value && $merge->head->hash === $head->head->hash)));
    }

    // Every open pull request, also on an unchanged listing that names none, because a head whose ledger says it waits for CI but whose pending row is gone would otherwise never be read again; the row is stored due, so the locked CI read, the lane admission and the settlement decide it as for any pending head. Never a head with a started round, because a green read after a pending CI rerun removes its row without a line, so it would be read on every tick. No forge call here: the transaction holds the write lock.
    /**
     * @param list<OpenChange> $open
     */
    private function restoreStuck(string $project, array $open, OpenChangeListing $listing): void
    {
        $now = $this->clock->now();

        foreach ($this->pending->withoutRow($project, $open) as $head) {
            if ($this->ledger->waitsForItsCi($project, $head, $now) && !$this->rounds->hasStartedAt($project, $head) && $this->pending->restoreMissing($project, $head)) {
                $this->logger->warning('A head waited for its CI without a pending row, so it is read again.', ['project' => $project, 'change' => $head->id->value, 'head' => $head->head->hash, 'cause' => 'pending_row_missing', 'listing' => $listing->isUnchanged() ? 'unchanged' : 'changed']);
            }
        }
    }

    // Every closed pull request once, not only the pending heads, because a round that started deleted its pending row and the board learns from this line that a judged review of a closed or merged pull request is done; a pending head wins, because it is the head the watcher still waited on.
    /**
     * @param list<OpenChange> $pending
     * @param list<OpenChange> $seen
     *
     * @return list<OpenChange>
     */
    private function closedOnce(array $pending, array $seen): array
    {
        $forgotten = array_map(static fn (OpenChange $head): string => $head->id->value, $pending);

        return [...$pending, ...array_values(array_filter($seen, static fn (OpenChange $head): bool => !in_array($head->id->value, $forgotten, true)))];
    }

    // Recorded inside that transaction, so a line the ledger refuses brings the rows and the listing's record back, and the next tick forgets them again; without the line, the card of a failed head would promise a try that never comes.
    /**
     * @param list<OpenChange> $closed
     */
    private function recordForgotten(string $project, array $closed): void
    {
        foreach ($closed as $head) {
            $this->ledger->headForgotten($project, $head);
        }
    }

    /**
     * @param list<OpenChange> $changes
     *
     * @return list<ChangeId>
     */
    private function idsOf(array $changes): array
    {
        return array_map(static fn (OpenChange $change): ChangeId => $change->id, $changes);
    }

    // By commit, not by every changed field, because a title edit or a new timestamp at the same head changes nothing a view derives from the head; a pull request listed for the first time counts, because no head of it was listed before.
    /**
     * @param list<OpenChange> $before
     * @param list<OpenChange> $changed
     */
    private function headsMoved(array $before, array $changed): bool
    {
        $heads = array_column(array_map(static fn (OpenChange $head): array => [$head->id->value, $head->head->hash], $before), 1, 0);

        return array_any($changed, static fn (OpenChange $head): bool => ($heads[$head->id->value] ?? null) !== $head->head->hash);
    }

    // Every head the lane has not taken, not only this listing's, so a head whose queue write failed or whose worker stopped is queued by a later tick; a title or label edit leaves the head as queued and is not a push.
    private function queueInTheReviewLane(string $project): void
    {
        foreach ($this->find->unqueued($project) as $open) {
            try {
                $this->reviewLane->queue($project, $open->id, $open->head);
            } catch (Exception|LandingNotChanged) {
                // The lane logged the failure; the head stays unqueued, so the next tick tries again and logs again while the failure lasts, on purpose: each line is one failed try.
                continue;
            }

            // Never throws, because a refused acknowledgement must not stop the heads after this one; a later tick queues that head again and logs again while refusals last, on purpose: each retry can fail on its own, and each line is one failed try.
            $this->find->markQueued($project, $open);
        }
    }
}
