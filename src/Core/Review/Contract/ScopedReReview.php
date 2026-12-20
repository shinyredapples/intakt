<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

// What a reviewer is told of its own last review of the change, because its re-review is shown only the delta from that head: docs/design/05-architecture/07-reviews.md
final readonly class ScopedReReview
{
    public function __construct(
        public string $reviewedHead,
        public Verdict $earlier,
    ) {
    }
}
