<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Contract;

use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;

interface BaseConflicts
{
    // Asked of the head the branch listing showed, because an answer about another head would rank work that is not there; a forge that has not worked the answer out yet fails, because a guess would rank a merge of main as other work.
    /**
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     */
    public function conflictsWithBase(string $project, BranchPullRequest $pull): bool;
}
