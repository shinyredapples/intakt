<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Contract;

use DateTimeImmutable;

// Names the drain row one deploy placed, so its end touches no drain the owner placed; its end moment bounds the deploy's command, so the command never runs past the drain.
final readonly class DeployDrain
{
    public function __construct(
        public int $position,
        public DateTimeImmutable $until,
    ) {
    }
}
