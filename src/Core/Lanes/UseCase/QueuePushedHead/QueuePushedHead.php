<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\QueuePushedHead;

use Doctrine\DBAL\Exception;
use Intakt\Core\Lanes\Contract\ReviewLaneQueue;
use Intakt\Core\Lanes\Domain\PushedHead;
use Intakt\Core\Lanes\Infrastructure\ClosedChangeHeads;
use Intakt\Core\Lanes\Infrastructure\ReviewLaneHeads;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;

// Due at once, so the lane's next turn looks at the pushed head's CI first thing.
final readonly class QueuePushedHead implements ReviewLaneQueue
{
    public function __construct(
        private ReviewLaneHeads $heads,
        private ClockInterface $clock,
        private LoggerInterface $logger,
        private ClosedChangeHeads $closed,
    ) {
    }

    public function queue(string $project, ChangeId $change, CommitId $head): void
    {
        try {
            $this->heads->queue(new PushedHead($project, $change, $head), $this->clock->now());
        } catch (Exception $failure) {
            $this->logger->error('Could not queue a pushed head in the review lane.', ['project' => $project, 'change' => $change->value, 'head' => $head->hash, 'exception' => $failure]);

            throw $failure;
        }
    }

    public function forgetClosed(string $project, array $open): void
    {
        try {
            $this->closed->forget($project, $open);
        } catch (Exception $failure) {
            $this->logger->error('Could not take the closed pull requests out of the review lane.', ['project' => $project, 'exception' => $failure]);

            throw $failure;
        }
    }
}
