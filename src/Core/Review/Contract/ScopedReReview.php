<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

// What a reviewer is told of its own last review of the change, because its re-review is shown only the delta from that head: docs/design/05-architecture/07-reviews.md
final readonly class ScopedReReview
{
    public function __construct(
        public string $reviewedHead,
        // Its findings under the ledger's ids, because two reviewers can give different findings the same id of their own, and the reviewer names a finding by the id it is shown here.
        public Verdict $earlier,
    ) {
    }
}
