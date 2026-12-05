<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

// The first round on an earlier head that flagged a recurring P1, because module contracts carry typed objects and never lists of strings.
final readonly class EarlierRound
{
    public function __construct(
        public string $round,
    ) {
    }
}
