<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\ReworkPullRequest;

final readonly class ReworkBuildRequest
{
    public function __construct(
        public ReworkRequest $rework,
        public string $remote,
        public string $directory,
        public string $image,
    ) {
    }
}
