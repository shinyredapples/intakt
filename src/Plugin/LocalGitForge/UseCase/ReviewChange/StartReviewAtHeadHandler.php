<?php

declare(strict_types=1);

namespace Intakt\Plugin\LocalGitForge\UseCase\ReviewChange;

use Intakt\Core\Platform\Contract\AsCommandHandler;
use Intakt\Core\Review\Contract\QueuedRound;
use Intakt\Core\Review\Contract\StartReviewAtHead;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ClosedPullRequestStop;

#[AsCommandHandler]
final readonly class StartReviewAtHeadHandler
{
    public function __construct(
        private ClosedPullRequestStop $closed,
        private LocalChangeReview $review,
    ) {
    }

    public function __invoke(StartReviewAtHead $command): QueuedRound
    {
        $this->stopWhenClosed($command);

        return $this->review->startAt(ReviewChangeInput::startedBy($command->start), $command->head);
    }

    // Before the head is fetched and its diff read, because a pull request merged or closed since it was picked has nothing left to review. Not read again after the caller's own read, which the watcher makes before its start transaction.
    private function stopWhenClosed(StartReviewAtHead $command): void
    {
        if ($command->readOpen) {
            return;
        }

        $this->closed->readOpen($command->start->project, new ChangeId($command->start->round->change), $command->head);
    }
}
