<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

use NoDiscard;

// Marks a pair already identified as a blocker, so detection stays with the caller and the forge only writes (docs/design/05-architecture/08-merge.md#blockers).
interface BlockerMarks
{
    // The issue is written first and a failed write is thrown, never swallowed, because adding a mark that is already there changes nothing and a repeat of the same call completes the pair.
    /**
     * @throws ChangeNotFound
     * @throws ForgeWriteFailed
     */
    public function markBlocker(string $project, int $issue, ChangeId $change): void;

    // Only another open pull request of the project counts, because a blocker that merged or closed holds nothing back, an issue's mark alone may be half of a pair, and a head's own mark cannot excuse its own failure. Named, so the lane can later ask whether that blocker merged.
    /**
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     */
    #[NoDiscard('an open blocker nobody reads sends heads back for a failure their change did not cause')]
    public function openBlockerBesides(string $project, ChangeId $change): ?ChangeId;
}
