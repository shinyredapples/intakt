<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\UseCase\WatchPullRequests;

use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Intakt\Core\Lanes\Contract\ClosedChangeCleanup;
use Intakt\Core\Lanes\Contract\ReviewLaneQueue;
use Intakt\Core\Watcher\Contract\ListingInProgress;
use Intakt\Core\Watcher\UseCase\FindChangedPullRequests\FindChangedPullRequests;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\OpenChange;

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
        $this->find->whileListing($project, function (Closure $fetchListing) use ($project): void {
            // Fetched before the transaction, because the forge call is a network round trip and the transaction holds the write lock on SQLite.
            $recordListing = $fetchListing();
            $this->connection->transactional(fn () => $this->recordListing($project, $recordListing));
            // After the commit, because the lane's queue must run outside a caller's transaction; still under the listing's lock, because an overlapping tick that listed a newer head must not queue it before this tick queues the older one.
            $this->queueInTheReviewLane($project);
        });
    }

    /**
     * @param Closure(): list<OpenChange> $recordListing
     */
    private function recordListing(string $project, Closure $recordListing): void
    {
        $this->takeTheWriteLockFirstOnSqlite();
        $changed = $recordListing();
        $open = $this->find->openOf($project);
        // Every open pull request, not only the changed ones, because one listed before its opening record was written may never change again.
        $this->handedToIntakt->recognizeAmong($project, $open);
        $this->pending->enqueue($project, $changed);
        $this->recordForgotten($project, $this->pending->forgetClosed($project));
        // From every open pull request the listing names, not only the pending heads it forgot, because a head whose round started has no pending row but may still hold a review lane entry.
        $this->closedHeads->forgetClosed($project, array_map(static fn (OpenChange $change): ChangeId => $change->id, $open));
    }

    // An empty write before the listing's first read, because SQLite lets a transaction wait out another writer through its busy timeout only before it has read, and this transaction writes the listing's record after reading its validator; without it the tick fails at once with "database is locked" and the message is dropped.
    private function takeTheWriteLockFirstOnSqlite(): void
    {
        if ($this->connection->getDatabasePlatform() instanceof SQLitePlatform) {
            $this->connection->executeStatement('UPDATE watcher_seen_change SET queued_head = queued_head WHERE 1 = 0');
        }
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
