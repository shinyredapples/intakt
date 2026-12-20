<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\PublishVerdict;

use DateTimeImmutable;

// The limit in force when the head was handed over, and when, so a later verdict of the head can be told from one that came before the hand-over.
final readonly class ReviewCycleClaim
{
    public function __construct(
        public int $limit,
        public DateTimeImmutable $handedOverAt,
    ) {
    }
}
