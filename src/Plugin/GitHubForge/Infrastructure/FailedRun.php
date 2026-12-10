<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

// The base is the main commit GitHub lists for the pull request on the run, null when it names none, so the excerpt can refuse a run whose main it has not checked.
final readonly class FailedRun
{
    public function __construct(
        public RepositoryAddress $repository,
        public int $id,
        public int $attempt,
        public ?string $base,
    ) {
    }
}
