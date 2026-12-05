<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

// Announced once a round's judging failed for good, because no judge reads the checkout after that either, and only the module that made it can remove it.
final readonly class RoundJudgingFailed
{
    public function __construct(
        public string $roundId,
        public string $checkoutRoot,
    ) {
    }
}
