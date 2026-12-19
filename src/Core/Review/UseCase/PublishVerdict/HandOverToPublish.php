<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\PublishVerdict;

// The first claim's limit travels with the newest one, because the head's comment marker names a limit only once a later claim of the same head changed it (issue #5293).
final readonly class HandOverToPublish
{
    public function __construct(
        public int $limit,
        public ?int $firstLimit,
    ) {
    }

    // An unknown first limit counts as unchanged, because the comment posted under the head-only marker may state the newest limit and a second comment would repeat it.
    public function changedTheFirstLimit(): bool
    {
        return null !== $this->firstLimit && $this->firstLimit !== $this->limit;
    }
}
