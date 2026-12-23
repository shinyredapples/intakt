<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Contract;

use Intakt\Plugin\Forge\Contract\Change;

// The answer to WholeChangeAt, with what main itself changed in one value, because both come from one read and a size without the second would take an edit of main for a move.
final readonly class WholeChange
{
    public function __construct(
        public Change $change,
        // From the oldest commit where the branch left main to the merge base, so it is empty for a branch that never merged main, because nothing was carried then.
        public string $mainsDocsPatch,
    ) {
    }
}
