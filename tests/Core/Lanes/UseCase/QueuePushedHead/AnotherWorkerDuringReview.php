<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\UseCase\QueuePushedHead;

use Closure;
use Intakt\Core\Merge\Contract\LandingQueue;
use Intakt\Core\Merge\Contract\LandingRelease;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;

// Runs another worker's step inside the push's review, which landing calls after it recognized the push and before it releases anything, so a test can force that order.
final readonly class AnotherWorkerDuringReview implements LandingQueue
{
    /**
     * @param Closure(): void $step
     */
    public function __construct(
        private LandingQueue $landing,
        private Closure $step,
    ) {
    }

    public function handReadyHead(string $project, ChangeId $change, CommitId $head): void
    {
        $this->landing->handReadyHead($project, $change, $head);
    }

    public function release(string $project, ChangeId $change, LandingRelease $why): bool
    {
        return $this->landing->release($project, $change, $why);
    }

    public function receivePush(string $project, ChangeId $change, CommitId $pushed, Closure $review): bool
    {
        return $this->landing->receivePush($project, $change, $pushed, function () use ($review): void {
            ($this->step)();
            $review();
        });
    }

    public function releaseClosed(string $project, array $open): array
    {
        return $this->landing->releaseClosed($project, $open);
    }
}
