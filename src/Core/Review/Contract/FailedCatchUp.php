<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class FailedCatchUp
{
    public function __construct(
        public string $project,
        // The merged pull request, because the review is of what it landed.
        public string $change,
        public string $role,
        // Names the hand-over, because two reviewers can owe a catch-up of one pull request and each hand-over ends with its next run.
        public string $failedRun,
        // In Intakt's own words, never the reviewer's; null when the reviewer said it was blocked and named no reason.
        public ?string $reason,
    ) {
    }
}
