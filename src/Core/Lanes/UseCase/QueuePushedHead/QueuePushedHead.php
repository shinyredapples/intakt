<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\QueuePushedHead;

use Doctrine\DBAL\Exception;
use Intakt\Core\Lanes\Contract\ReviewLaneQueue;
use Intakt\Core\Lanes\Domain\PushedHead;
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
    ) {
    }

    public function queue(string $project, ChangeId $change, CommitId $head): void
    {
        try {
            $this->heads->queue(new PushedHead($project, $change, $head), $this->clock->now());
        } catch (Exception $failure) {
            // Logged, not thrown, because the caller's listing is already recorded as seen, so a throw would lose this push just the same and every push after it in the same listing too.
            $this->logger->error('Could not queue a pushed head in the review lane.', ['project' => $project, 'change' => $change->value, 'head' => $head->hash, 'exception' => $failure]);
        }
    }
}
