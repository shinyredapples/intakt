<?php

declare(strict_types=1);

namespace Intakt\Core\Memory\Contract;

// The owner's whole list, kept apart from ProjectMemory because a reviewer is handed that one and needs only the entries on the files it reviews.
interface SettledFindings
{
    /**
     * @return list<SettledEntry>
     */
    public function of(string $project): array;
}
