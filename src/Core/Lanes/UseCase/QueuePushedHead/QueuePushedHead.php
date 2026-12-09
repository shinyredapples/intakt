<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\QueuePushedHead;

use Doctrine\DBAL\Exception;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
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
            $this->logger->error('Could not queue a pushed head in the review lane.', ['project' => $project, 'change' => $change->value, 'head' => $head->hash, 'exception' => $failure]);

            throw $failure;
        }
    }

    public function queueAgainUnlessReplaced(string $project, ChangeId $change, CommitId $head): void
    {
        try {
            $this->heads->queueNew(new PushedHead($project, $change, $head), $this->clock->now());
        } catch (UniqueConstraintViolationException) {
            // The change holds an entry already, for this head or a newer one a listing queued meanwhile, and either must stay as it is.
            return;
        }
    }

    public function clearFinished(string $project, ChangeId $change, CommitId $head): void
    {
        $this->heads->clearFinished($project, $change, $head->hash);
    }

    public function forget(string $project, ChangeId $change): void
    {
        $this->heads->forget($project, $change);
    }
}
