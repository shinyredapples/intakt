<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\UseCase\WatchPullRequests;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception;
use Intakt\Core\Lanes\Contract\ClosedChangeCleanup;
use Intakt\Core\Lanes\Contract\ReviewLaneQueue;
use Intakt\Core\Platform\Contract\SqliteWriteLock;
use Intakt\Core\Watcher\Contract\ListingInProgress;
use Intakt\Core\Watcher\UseCase\FindChangedPullRequests\FindChangedPullRequests;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Plugin\Forge\Contract\OpenChangeListing;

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
            // Fetched before the transaction, because the forge call is a network round trip and the transaction holds the write lock on SQLite.
            $listing = $this->find->fetchListing($project);
            $this->connection->transactional(fn () => $this->recordListing($project, $listing));
            // After the commit, because the lane's queue must run outside a caller's transaction; still under the listing's lock, because an overlapping tick that listed a newer head must not queue it before this tick queues the older one.
            $this->queueInTheReviewLane($project);
        });
    }

    // The write lock is taken before the first read in this transaction (the seen rows and the ledger are read, then written), because SQLite waits out another writer only before a transaction has read; the forge listing is already fetched, so the lock is not held over the network.
    private function recordListing(string $project, OpenChangeListing $listing): void
    {
        SqliteWriteLock::takeFirst($this->connection, 'watcher_seen_change', 'queued_head');
        $recorded = $this->find->recordListing($project, $listing);
        $open = $this->find->openOf($project);
        // Every open pull request, not only the changed ones, because one listed before its opening record was written may never change again.
        $this->handedToIntakt->recognizeAmong($project, $open);
        $this->pending->enqueue($project, $recorded->changed);
        $forgotten = $this->pending->forgetClosed($project);
        $this->recordForgotten($project, $this->closedOnce($forgotten, $recorded->closed));
        $this->recordReopened($project, $open);
        // From every open pull request the listing names, not only the pending heads it forgot, because a head whose round started has no pending row but may still hold a review lane entry; the forgotten heads too, because the watcher's offer may have queued one while this listing waited for its pending row.
        $this->closedHeads->forgetClosed($project, $this->idsOf($open), $this->idsOf($forgotten));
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

    // Over every open pull request, not only the ones without a seen row before this listing, because the release before records a reopened pull request's seen row without the line (after a rollback), and an unchanged listing records no rows at all; the board reads the line to undo a close, and a reopening at the same head starts no round that would.
    /**
     * @param list<OpenChange> $open
     */
    private function recordReopened(string $project, array $open): void
    {
        foreach ($this->ledger->stillForgottenAmong($project, $open) as $head) {
            $this->ledger->headReopened($project, $head);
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

    // Every head the lane has not taken, not only this listing's, so a head whose queue write failed or whose worker stopped is queued by a later tick; a title or label edit leaves the head as queued and is not a push.
    private function queueInTheReviewLane(string $project): void
    {
        foreach ($this->find->unqueued($project) as $open) {
            try {
                $this->reviewLane->queue($project, $open->id, $open->head);
            } catch (Exception) {
                // The lane logged the failure; the head stays unqueued, so the next tick tries again and logs again while the failure lasts, on purpose: each line is one failed try.
                continue;
            }

            // Never throws, because a refused acknowledgement must not stop the heads after this one; a later tick queues that head again and logs again while refusals last, on purpose: each retry can fail on its own, and each line is one failed try.
            $this->find->markQueued($project, $open);
        }
    }
}
