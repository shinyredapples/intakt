<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

// The review lane writes it and the cycle count and the rework read it, so its fields and its change matching live in one place.
final readonly class RedCiSentBack
{
    // $requestsBefore is the change's published requests for changes when the row was written, because a publication's time and the row's time can be equal, and only this count places the send-back between them.
    public function __construct(
        public string $project,
        public string $change,
        public string $head,
        public int $failedJobs,
        public int $requestsBefore,
        // A failure by default, because rows written before #4792 carry no cause.
        public RedCiCause $cause = RedCiCause::CiFailed,
    ) {
    }

    // Matched by the canonical change, like the rounds, so every head the change pushed counts in one row.
    public function isOf(string $change): bool
    {
        return ChangeAddress::sameChange($this->change, $change);
    }

    public function isOfHead(string $change, string $head): bool
    {
        return $this->head === $head && $this->isOf($change);
    }
}
