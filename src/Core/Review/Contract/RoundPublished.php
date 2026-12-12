<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

// Announced after the forge took a verdict and its owner ask is recorded, because the pull request's status moves only then, and the views that show it learn it from no other event.
final readonly class RoundPublished
{
    public function __construct(
        public string $roundId,
    ) {
    }
}
