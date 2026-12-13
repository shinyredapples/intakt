<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

use NoDiscard;

// Apart from HeadChecks, because blocker detection needs the gate that failed on an exact head, and a red workflow or job alone names no gate (docs/design/05-architecture/08-merge.md#blockers).
interface CiGateEvidence
{
    // Only the branch's own runs at its pinned head count (a push, the nightly or a manual run), because a pull request run on the same commit is that pull request's evidence, not the branch's.
    /**
     * @return list<FailedCiGate>
     *
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     */
    #[NoDiscard('evidence nobody reads leaves a gate failing on the branch unseen')]
    public function failedGatesOnBranch(string $project, ForgeBranch $branch): array;

    // Only runs of this exact head that list this pull request count, because a run of another pull request on the same head must not hide or add a failure.
    /**
     * @return list<FailedCiGate>
     *
     * @throws ChangeNotFound
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     */
    #[NoDiscard('evidence nobody reads leaves a gate failing on the head unseen')]
    public function failedGatesOfChange(string $project, ChangeId $change, CommitId $head): array;
}
