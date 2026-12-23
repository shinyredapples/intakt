<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\UseCase\ReviewUnlandedMerge;

use Doctrine\DBAL\Connection;
use Intakt\Core\Merge\Contract\MergeLeftUnlanded;
use Intakt\Core\Platform\Contract\AsCommandHandler;
use Intakt\Core\Platform\Contract\SqliteWriteLock;
use Intakt\Core\Watcher\Contract\ListingInProgress;
use Intakt\Core\Watcher\UseCase\FindChangedPullRequests\FindChangedPullRequests;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\PendingHeads;
use Intakt\Plugin\Forge\Contract\OpenChange;

// A listing during the landing turn records the merge as seen and leaves it out of review, so nothing would ever name it again once that turn ends without landing it.
#[AsCommandHandler]
final readonly class ReviewUnlandedMergeHandler
{
    public function __construct(
        private FindChangedPullRequests $find,
        private PendingHeads $pending,
        private Connection $connection,
    ) {
    }

    // Under the listing's lock, because a running listing may still be about to record the merge as seen.
    public function __invoke(MergeLeftUnlanded $left): void
    {
        try {
            $this->find->whileListing($left->project, fn () => $this->connection->transactional(fn () => $this->treatAsANewHead($left)));
        } catch (ListingInProgress $running) {
            throw UnlandedMergeWaits::forTheListing($running);
        }
    }

    // Nothing to do unless a listing left the merge to its landing turn and nothing made it a pending head since: one never listed is a new head to the next listing, a closed pull request or a newer push needs no review of it, and a message can come late or twice, after the review lane took the merge.
    private function treatAsANewHead(MergeLeftUnlanded $left): void
    {
        SqliteWriteLock::takeFirst($this->connection, 'watcher_seen_change', 'queued_head');
        $sentBack = $this->find->sendBackToReview($left->project, $left->change, $left->merged);
        if ($sentBack instanceof OpenChange) {
            $this->pending->enqueue($left->project, [$sentBack]);
        }
    }
}
