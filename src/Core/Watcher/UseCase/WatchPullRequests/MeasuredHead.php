<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\UseCase\WatchPullRequests;

use Intakt\Plugin\Forge\Contract\MainCheckDuration;
use Intakt\Plugin\Forge\Contract\MainCiRun;

// One attempt's check at one head of a pull request, read back from the ledger, so heads are compared after the forge lists only the newest one.
final readonly class MeasuredHead
{
    public function __construct(
        public string $head,
        public MainCiRun $run,
        public MainCheckDuration $check,
    ) {
    }
}
