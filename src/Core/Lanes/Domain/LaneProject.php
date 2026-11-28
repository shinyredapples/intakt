<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Domain;

// The remote and the image travel with the project, because no project setting names them yet and intakt:build:task takes them from its caller too.
final readonly class LaneProject
{
    public function __construct(
        public string $project,
        public string $remote,
        public string $image,
    ) {
    }
}
