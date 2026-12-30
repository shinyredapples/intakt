<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

use Intakt\Core\Git\Contract\ProtectedChanges;

// What the whole change does to protected paths at the head under review, because a reviewer's class is of that part and never of a delta: docs/design/05-architecture/08-merge.md
final readonly class ProtectedPart
{
    public function __construct(
        public ProtectedChanges $changes,
        // Null for a reviewer shown the whole diff, because that holds the part already; one shown only a delta needs it beside the delta.
        public ?string $diff = null,
    ) {
    }
}
