<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\UseCase\WatchPullRequests;

use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception;
use Intakt\Core\Lanes\Contract\ReviewLaneQueue;
use Intakt\Core\Watcher\Contract\ListingInProgress;
use Intakt\Core\Watcher\UseCase\FindChangedPullRequests\FindChangedPullRequests;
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
    ) {
    }

    // One transaction with the listing's record, because a listing recorded as seen names those pull requests never again, so they must be recognized and queued or the record undone; committed under the listing's lock, because an overlapping tick would otherwise read the ledger before this one's handed-to-Intakt lines and append them again.
    /**
     * @throws ListingInProgress
     * @throws ForgeRateLimited
     */
    public function enqueue(string $project): void
    {
        $this->find->whileListing($project, function (Closure $listChanged) use ($project): void {
            $this->connection->transactional(fn () => $this->recordListing($project, $listChanged));
            // After the commit, because the lane's queue must run outside a caller's transaction; still under the listing's lock, because an overlapping tick that listed a newer head must not queue it before this tick queues the older one.
            $this->queueInTheReviewLane($project);
        });
    }

    /**
     * @param Closure(): list<OpenChange> $listChanged
     */
    private function recordListing(string $project, Closure $listChanged): void
    {
        $openBefore = $this->find->openOf($project);
        $changed = $listChanged();
        // Every open pull request, not only the changed ones, because one listed before its opening record was written may never change again.
        $this->handedToIntakt->recognizeAmong($project, $this->find->openOf($project));
        $this->pending->enqueue($project, $changed);
        $this->recordForgotten($project, $this->pending->forgetClosed($project));
        $this->removeClosedFromTheReviewLane($project, $openBefore);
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

    // Compared with the open set before the listing, because a closed pull request's pending row may be gone already while its lane entry still holds the review cap; inside the listing's transaction, so a failed delete brings the listing's record back and the next tick finds the closure again.
    /**
     * @param list<OpenChange> $openBefore
     */
    private function removeClosedFromTheReviewLane(string $project, array $openBefore): void
    {
        $stillOpen = array_map(static fn (OpenChange $open): string => $open->id->value, $this->find->openOf($project));

        foreach ($openBefore as $before) {
            if (!in_array($before->id->value, $stillOpen, true)) {
                $this->reviewLane->removeClosed($project, $before->id);
            }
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
