<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Domain;

// The project a lane builds for, with the remote its mirror follows and the job image its builds run in, as intakt:build:task takes them.
final readonly class LaneProject
{
    public function __construct(
        public string $project,
        public string $remote,
        public string $image,
    ) {
    }
}
