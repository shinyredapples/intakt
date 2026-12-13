<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

// Apart from Forge, because only a forge with comments carries the owner's approval of a head, and a forge without one settles nothing for the owner.
interface OwnerApprovals
{
    // Only the owner's own approval naming this exact head counts, because a builder can make a commit whose short id matches the one the owner approved (docs/design/05-architecture/08-merge.md); and only one given after the round's verdict reached the pull request, because the owner approves the findings they were shown, not a head they approved before.
    /**
     * @throws ChangeNotFound
     * @throws ForgeRateLimited
     * @throws ForgeReadFailed
     */
    public function approvesHead(string $project, ChangeId $change, CommitId $head, ReviewToken $round): bool;
}
