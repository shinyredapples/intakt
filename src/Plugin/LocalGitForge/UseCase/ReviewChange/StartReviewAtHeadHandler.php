<?php

declare(strict_types=1);

namespace Intakt\Plugin\LocalGitForge\UseCase\ReviewChange;

use Intakt\Core\Platform\Contract\AsCommandHandler;
use Intakt\Core\Review\Contract\QueuedRound;
use Intakt\Core\Review\Contract\StartReviewAtHead;
use Intakt\Plugin\Forge\Contract\BranchChangeState;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\PullRequestClosed;
use Intakt\Plugin\Forge\Contract\PullRequestStates;
use Psr\Log\LoggerInterface;

#[AsCommandHandler]
final readonly class StartReviewAtHeadHandler
{
    public function __construct(
        private PullRequestStates $pullRequests,
        private LoggerInterface $logger,
        private LocalChangeReview $review,
    ) {
    }

    public function __invoke(StartReviewAtHead $command): QueuedRound
    {
        $this->stopWhenClosed($command);

        return $this->review->startAt(ReviewChangeInput::startedBy($command->start), $command->head);
    }

    // Before the head is fetched and its diff read, because a pull request merged or closed since it was picked has nothing left to review, and its verdict would stand on a head nobody acts on. Not read again after the caller's own read, which the watcher makes before its start transaction.
    private function stopWhenClosed(StartReviewAtHead $command): void
    {
        if ($command->readOpen) {
            return;
        }

        $change = new ChangeId($command->start->round->change);
        $state = $this->pullRequests->stateOf($command->start->project, $change);

        if (!$state instanceof BranchChangeState || BranchChangeState::Open === $state) {
            return;
        }

        $this->logger->info('The pull request {change} of {project} is {state}, so its review at {head} stops before its diff is read.', ['change' => $change->value, 'project' => $command->start->project, 'state' => $state->value, 'head' => $command->head->hash]);

        throw PullRequestClosed::before($change, $state);
    }
}
