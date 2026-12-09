<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Domain;

final readonly class FailedJob
{
    public function __construct(
        public int $id,
        public string $name,
        public ?FailedStep $failedStep,
        // Null when the run belongs to no revision of the reworked pull request, because another pull request's run of the same head ran workflows the scan never read.
        public ?RunRevision $revision,
    ) {
    }
}
