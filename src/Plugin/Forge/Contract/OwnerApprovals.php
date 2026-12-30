<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

// Apart from Forge, because only a forge with comments and reviews carries the owner's decision on a head, and a forge without them settles nothing for the owner.
interface OwnerApprovals
{
    // The newest one only, because a later decision of the owner replaces an earlier one on the same head; and only one naming this exact head, because a builder can make a commit whose short id matches the one the owner approved (docs/design/05-architecture/08-merge.md). Without a decision while the owner decided nothing that counts.
    /**
     * @throws ChangeNotFound
     * @throws ForgeRateLimited
     * @throws ForgeReadFailed
     */
    public function newestDecisionOn(string $project, ChangeId $change, CommitId $head): NewestOwnerDecision;

    // The same for heads the pull request showed before, by their commit id, because the owner can answer there, or take an approval back, after the branch moved on. All in one read, because a forge lists the words of the whole pull request together.
    /**
     * @param non-empty-list<CommitId> $heads
     *
     * @return array<string, NewestOwnerDecision>
     *
     * @throws ChangeNotFound
     * @throws ForgeRateLimited
     * @throws ForgeReadFailed
     */
    public function newestDecisionsOnEarlier(string $project, ChangeId $change, array $heads): array;
}
