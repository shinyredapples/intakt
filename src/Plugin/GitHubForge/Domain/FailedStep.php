<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Domain;

use DateTimeImmutable;

// The first failed step of a job with the moments GitHub gives for it, because a job's log holds every step and only this one's lines tell the Developer what failed.
final readonly class FailedStep
{
    public function __construct(
        public string $name,
        public ?DateTimeImmutable $startedAt,
        public ?DateTimeImmutable $completedAt,
    ) {
    }
}
