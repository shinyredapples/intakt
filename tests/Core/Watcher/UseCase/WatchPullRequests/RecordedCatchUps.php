<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher\UseCase\WatchPullRequests;

use Intakt\Core\Lanes\Contract\CycleHandOverCatchUp;
use Override;

// Keeps the projects the watcher asked to catch up, so a test sees which passes asked without running the lane's catch-up.
final class RecordedCatchUps implements CycleHandOverCatchUp
{
    /** @var list<string> */
    public array $projects = [];

    #[Override]
    public function catchUpIn(string $project): void
    {
        $this->projects[] = $project;
    }
}
