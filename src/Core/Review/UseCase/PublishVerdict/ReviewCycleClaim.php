<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\PublishVerdict;

// The limit in force when the head was handed over, and the change as the hand-over recorded it, so the answer's marker stays the one its first publication posted whichever spelling of the change a later reader lists.
final readonly class ReviewCycleClaim
{
    public function __construct(
        public int $limit,
        public string $change,
    ) {
    }
}
