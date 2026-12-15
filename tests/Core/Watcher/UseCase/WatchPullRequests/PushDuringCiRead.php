<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher\UseCase\WatchPullRequests;

use Closure;
use Intakt\Plugin\Forge\Contract\CiState;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\HeadChecks;

// Runs the push right after the watcher's CI read, because a push between the listing and the head's confirmation cancels the listed head's run.
final readonly class PushDuringCiRead implements HeadChecks
{
    /**
     * @param Closure(): void $push
     */
    public function __construct(
        private HeadChecks $checks,
        private Closure $push,
    ) {
    }

    public function ciStateOf(string $project, CommitId $head): CiState
    {
        $read = $this->checks->ciStateOf($project, $head);
        ($this->push)();

        return $read;
    }
}
