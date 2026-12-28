<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\UseCase\QueuePushedHead;

use Closure;
use Intakt\Core\Merge\Contract\LandingQueue;
use Intakt\Core\Merge\Contract\LandingRelease;
use Intakt\Core\Merge\Contract\PushedCommit;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\OpenChange;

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

    public function handListedHead(string $project, OpenChange $listed, string $sentByRound): void
    {
        $this->landing->handListedHead($project, $listed, $sentByRound);
    }

    public function release(string $project, ChangeId $change, LandingRelease $why): bool
    {
        return $this->landing->release($project, $change, $why);
    }

    public function receivePush(PushedCommit $pushed, Closure $review): bool
    {
        return $this->landing->receivePush($pushed, function () use ($review): void {
            ($this->step)();
            $review();
        });
    }

    public function releaseClosed(string $project, array $open): array
    {
        return $this->landing->releaseClosed($project, $open);
    }
}
