<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

use Intakt\Core\Git\Contract\BranchMerge;
use Intakt\Core\Git\Contract\MainConflicts;
use Intakt\Core\Git\Contract\MainStanding;
use Intakt\Core\Git\Contract\PreparedMerge;
use NoDiscard;

// The forge's side of a landing, because only the forge plugin knows the project's push address and holds its credential (docs/design/05-architecture/08-merge.md, steps 3 and 4 and main is merged in last).
interface LandingBranches
{
    /**
     * @throws ForgeWriteFailed
     */
    #[NoDiscard('a conflict pushes nothing and has to reach the landing')]
    public function prepareMerge(BranchMerge $merge): PreparedMerge|MainConflicts;

    /**
     * @throws ForgeWriteFailed
     */
    public function publishMerge(PreparedMerge $merge): void;

    // Thrown only when nothing was pushed, because a push that ran is answered by where main stands.
    /**
     * @throws ForgeWriteFailed
     */
    #[NoDiscard('a landing that did not reach main must not be recorded as one')]
    public function moveMain(BranchMerge $landing): MainStanding;

    // Pushes nothing, so a landing whose answer was lost can be asked about again and again.
    /**
     * @throws ForgeWriteFailed
     */
    #[NoDiscard('the answer is the only trace of a push whose response was lost')]
    public function standingOnMain(BranchMerge $landing): MainStanding;
}
