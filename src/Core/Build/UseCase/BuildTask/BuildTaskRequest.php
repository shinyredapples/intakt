<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\BuildTask;

final readonly class BuildTaskRequest
{
    public function __construct(
        public string $project,
        public int $issue,
        public string $remote,
        public string $branch,
        public string $directory,
        public string $image,
        // Only in a rework: the sent-back head its decision accepted, which the clone must hold, because feedback on that head must not be applied to a later one.
        public ?string $head = null,
    ) {
    }
}
