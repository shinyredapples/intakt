<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Domain;

final readonly class ProjectOverride
{
    public function __construct(
        public string $project,
        public string $value,
    ) {
    }
}
