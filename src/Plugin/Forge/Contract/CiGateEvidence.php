<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

use DateTimeImmutable;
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

    // Only runs of the project's own CI workflow at this exact head that list this pull request count, because a run of another pull request on the same head must not hide or add a failure. Each failure names the base its run merged the head into (null when the forge listed none), because that base is part of the tree the run tested.
    /**
     * @return list<FailedCiGate>
     *
     * @throws ChangeNotFound
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     */
    #[NoDiscard('evidence nobody reads leaves a gate failing on the head unseen')]
    public function failedGatesOfChange(string $project, ChangeId $change, CommitId $head): array;

    // Only the project's own CI workflow counts, because any workflow of a pull request's head can name a step like the gate step and pass it. The answer is the whole second the latest passing gate step started (null without a pass), because a pass from before a failure elsewhere may predate what made it fail (a new advisory).
    /**
     * @throws ChangeNotFound
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     */
    #[NoDiscard('a pass nobody reads leaves a blocker fix unrecognized')]
    public function gatePassStartedAt(string $project, ChangeId $change, CommitId $head): ?DateTimeImmutable;
}
