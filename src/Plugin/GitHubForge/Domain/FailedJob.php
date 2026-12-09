<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Domain;

final readonly class FailedJob
{
    public function __construct(
        public int $id,
        public string $name,
        public ?string $failedStep,
    ) {
    }
}
