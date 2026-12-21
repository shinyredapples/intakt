<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

use Intakt\Core\Git\Contract\BranchMerge;
use Intakt\Core\Git\Contract\MainConflicts;
use Intakt\Core\Git\Contract\PreparedMerge;
use NoDiscard;

// The forge's side of the merge of main at landing, because only the forge plugin knows the project's push address and holds its credential (docs/design/05-architecture/08-merge.md, main is merged in last).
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
}
