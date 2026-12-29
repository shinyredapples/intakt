<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\PublishVerdict;

// The size and the limit as the hand-over recorded them, the size null for a change too large to read, and the change as recorded, so the answer's marker stays the same whichever spelling of the change a later delivery names.
final readonly class SizeHandOverClaim
{
    public function __construct(
        public ?int $characters,
        public int $limit,
        public string $change,
    ) {
    }
}
