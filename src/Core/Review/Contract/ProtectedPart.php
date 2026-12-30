<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

use Intakt\Core\Git\Contract\ProtectedChanges;

// What the whole change does to protected paths at the head under review, because a reviewer's class is of that part and never of a delta: docs/design/05-architecture/08-merge.md
final readonly class ProtectedPart
{
    public function __construct(
        public ProtectedChanges $changes,
        // Its part of the whole diff for a reviewer shown only a delta; null for one shown the whole diff, which holds it already.
        public ?string $diff = null,
    ) {
    }
}
