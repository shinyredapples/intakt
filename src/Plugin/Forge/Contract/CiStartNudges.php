<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

// Apart from HeadChecks, because only a forge that starts CI from pull request events can miss a start and be nudged into one.
interface CiStartNudges
{
    /**
     * @throws ChangeNotFound
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     */
    public function stateOf(string $project, ChangeId $change): BranchChangeState;

    // Starts the forge's pull request events again (on GitHub a close and a reopen), because a forge that missed a push starts a run on them.
    /**
     * @throws ChangeNotFound
     * @throws ForgeWriteFailed
     * @throws ForgeRateLimited
     */
    public function nudge(string $project, ChangeId $change): void;
}
