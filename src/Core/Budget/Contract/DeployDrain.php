<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Contract;

// Names the drain row one deploy placed, so its end touches no drain the owner or another deploy placed.
final readonly class DeployDrain
{
    public function __construct(
        public int $position,
    ) {
    }
}
