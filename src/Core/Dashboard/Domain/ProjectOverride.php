<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Domain;

// A project that sets its own value in the project file instead of the default.
final readonly class ProjectOverride
{
    public function __construct(
        public string $project,
        public string $value,
    ) {
    }
}
