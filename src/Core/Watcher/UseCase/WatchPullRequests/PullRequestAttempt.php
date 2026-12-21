<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\UseCase\WatchPullRequests;

use Intakt\Plugin\Forge\Contract\MainCiRun;
use Intakt\Plugin\Forge\Contract\OpenChange;

// One attempt of a CI run of an open pull request, because its line names the pull request and its head beside the run.
final readonly class PullRequestAttempt
{
    public function __construct(
        public string $project,
        public OpenChange $change,
        public MainCiRun $run,
    ) {
    }
}
