<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher\UseCase\WatchPullRequests;

use Intakt\Plugin\Forge\Contract\CiState;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\HeadChecks;
use Intakt\Tests\Core\Watcher\UseCase\AdmitHeads\RecordedChecks;

// The watcher's CI read, after which a rerun leaves the lane another recording, because the lane reads CI after the watcher and only a forced order shows what that gap does.
final readonly class RerunBetweenTheWatcherAndTheLane implements HeadChecks
{
    public function __construct(
        private RecordedChecks $checks,
        private string $watcherReads,
        private string $laneReads,
        private ?string $onlyHead,
    ) {
    }

    public function ciStateOf(string $project, CommitId $head): CiState
    {
        if (null !== $this->onlyHead && $head->hash !== $this->onlyHead) {
            return $this->checks->ciStateOf($project, $head);
        }

        $this->checks->recordAgain($head->hash, $this->watcherReads);
        $read = $this->checks->ciStateOf($project, $head);
        $this->checks->recordAgain($head->hash, $this->laneReads);

        return $read;
    }
}
