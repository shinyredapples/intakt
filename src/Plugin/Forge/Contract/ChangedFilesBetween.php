<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

use NoDiscard;

// Pinned to two commits instead of a pull request's base branch, because blocker detection must compare a head with the main it read, not with a base that moves meanwhile (docs/design/05-architecture/08-merge.md#blockers).
interface ChangedFilesBetween
{
    // The files the head changed since its merge base with the base commit, a rename as both its paths; null when the forge cannot list them completely, because a cut-off list proves no path untouched.
    /**
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     */
    #[NoDiscard('a list nobody reads proves nothing untouched')]
    public function changedFilesBetween(string $project, CommitRange $commits): ?ChangedFiles;
}
