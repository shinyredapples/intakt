<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

final readonly class FailedRunJob
{
    /**
     * @param array<mixed> $run
     * @param array<mixed> $job
     */
    public function __construct(
        public string $project,
        public RepositoryAddress $repository,
        public int $pullRequest,
        public array $run,
        public array $job,
    ) {
    }
}
