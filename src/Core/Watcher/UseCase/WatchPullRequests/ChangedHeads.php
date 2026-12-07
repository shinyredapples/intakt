<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\UseCase\WatchPullRequests;

use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DbalException;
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
            $pushed = $this->connection->transactional(fn (): array => $this->recordListing($project, $listChanged));
            // After the commit, because the lane's queue must run outside a caller's transaction; still under the listing's lock, because an overlapping tick that listed a newer head must not queue it before this tick queues the older one.
            $this->queueInTheReviewLane($project, $pushed);
        });
    }

    /**
     * @param Closure(): list<OpenChange> $listChanged
     *
     * @return list<OpenChange>
     */
    private function recordListing(string $project, Closure $listChanged): array
    {
        // Read before the listing records the new heads as seen, so a push is told apart from a pull request whose title or labels moved.
        $seenBefore = $this->find->openOf($project);
        $changed = $listChanged();
        // Every open pull request, not only the changed ones, because one listed before its opening record was written may never change again.
        $this->handedToIntakt->recognizeAmong($project, $this->find->openOf($project));
        $this->pending->enqueue($project, $changed);
        $this->recordForgotten($project, $this->pending->forgetClosed($project));

        return $this->pushedAmong($changed, $seenBefore);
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

    // A pull request seen for the first time counts as pushed too, because its head was never queued.
    /**
     * @param list<OpenChange> $changed
     * @param list<OpenChange> $seenBefore
     *
     * @return list<OpenChange>
     */
    private function pushedAmong(array $changed, array $seenBefore): array
    {
        $headsBefore = [];
        foreach ($seenBefore as $seen) {
            $headsBefore[$seen->id->value] = $seen->head->hash;
        }

        return array_values(array_filter($changed, static fn (OpenChange $open): bool => ($headsBefore[$open->id->value] ?? null) !== $open->head->hash));
    }

    /**
     * @param list<OpenChange> $pushed
     */
    private function queueInTheReviewLane(string $project, array $pushed): void
    {
        $unqueued = [];

        foreach ($pushed as $open) {
            try {
                $this->reviewLane->queue($project, $open->id, $open->head);
            } catch (DbalException) {
                $unqueued[] = $open;
            }
        }

        // Forgotten as seen, so the next tick lists these pull requests as changed again and queues them again; the lane logged the failure.
        if ([] !== $unqueued) {
            $this->find->forget($project, $unqueued);
        }
    }
}
