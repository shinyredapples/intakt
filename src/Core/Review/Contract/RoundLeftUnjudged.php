<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

// Announced once a round's judging failed for good, because no RoundJudged follows then and the module that made the checkout must still remove it.
final readonly class RoundLeftUnjudged
{
    public function __construct(
        public string $roundId,
        public string $checkoutRoot,
    ) {
    }
}
