<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\UseCase\WatchPullRequests;

// Two consecutive heads of one pull request whose checks were slow, kept together, because the issue names both.
final readonly class SlowHeads
{
    public function __construct(
        public string $change,
        public MeasuredHead $current,
        public MeasuredHead $previous,
    ) {
    }
}
