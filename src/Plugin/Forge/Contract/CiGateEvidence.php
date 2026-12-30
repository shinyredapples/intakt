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

    // Only the project's own CI workflow counts, because any workflow of a pull request's head can name a step like the gate step and pass it. The answer is the whole second the gates of the latest passing run started, the earliest of them when several jobs share the gates (null without a pass), because a pass from before a failure elsewhere may predate what made it fail (a new advisory).
    /**
     * @throws ChangeNotFound
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     */
    #[NoDiscard('a pass nobody reads leaves a blocker fix unrecognized')]
    public function gatePassStartedAt(string $project, ChangeId $change, CommitId $head): ?DateTimeImmutable;

    // Read from every run at this exact head, whichever pull request it lists or none (a push run), because the head's CI verdict counts them all, an older one beside a newer run of its workflow too, and from the head's check suites. The answer is a gate only when every failure there is a failed gate step of the project's own CI workflow whose vouched summaries all name that one gate (null otherwise), because a failure anywhere else (another workflow, another app's check suite, a cancel, a job without a summary, another failed step) is a failure of its own.
    /**
     * @throws ChangeNotFound
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     */
    #[NoDiscard('a sole failure nobody reads sends a head back for a gate that fails everywhere')]
    public function soleFailedGateOf(string $project, ChangeId $change, CommitId $head): ?string;
}
