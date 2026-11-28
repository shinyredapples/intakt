<?php

declare(strict_types=1);

namespace Intakt\Core\Build\Contract;

final readonly class TaskBuildOrder
{
    public function __construct(
        public string $project,
        public int $task,
        public string $remote,
        public string $branch,
        public string $directory,
        public string $image,
    ) {
    }
}
