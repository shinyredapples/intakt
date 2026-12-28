<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

// Read before the CI of a queued head, because a forge starts no pull request workflow on a pull request that conflicts with its base, so that CI would never come: see docs/design/05-architecture/08-merge.md#waiting-for-ci.
interface HeadConflicts
{
    // True only for a pull request into the project's default branch, because a conflict with another base says nothing about main. Answered only for the exact head of an open pull request, because an answer about another head, or a guess while the forge has not worked the answer out yet, would skip the CI of a head that merges; each of those fails the read instead.
    /**
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     * @throws ChangeNotFound
     */
    public function conflictsAtHead(string $project, ChangeId $change, CommitId $head): bool;

    // Not the opposite of a conflict, because only a pull request into the project's default branch that the forge says merges is one the owner may be asked about. Fails the read like conflictsAtHead().
    /**
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     * @throws ChangeNotFound
     */
    public function mergesIntoMain(string $project, ChangeId $change, CommitId $head): bool;
}
