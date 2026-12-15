<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

// Marks a pair already identified as a blocker, so detection stays with the caller and the forge only writes (docs/design/05-architecture/08-merge.md#blockers).
interface BlockerMarks
{
    // The issue is written first and a failed write is thrown, never swallowed, because adding a mark that is already there changes nothing and a repeat of the same call completes the pair.
    /**
     * @throws ChangeNotFound
     * @throws ForgeWriteFailed
     */
    public function markBlocker(string $project, int $issue, ChangeId $change): void;
}
