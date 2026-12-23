<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Contract;

interface MarkedBlockers
{
    // Intakt's own marks, never the forge's label, because anyone with write access can add that by hand; also of pull requests closed since, because the lane does not hear of a merge. Grouped by pull request with one mark per head, because a slow confirmation can record an older head's mark after its replacement's, so only the listed head tells which one counts.
    /**
     * @return list<non-empty-list<MarkedBlocker>>
     */
    public function headsOfEachChange(): array;
}
