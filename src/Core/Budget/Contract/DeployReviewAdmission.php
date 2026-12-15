<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Contract;

// Read by a review round's start while it holds the round-start lock, because a deploy closes admission under that same lock in the step that finds the install idle, so no round can start between that finding and the deploy's end.
interface DeployReviewAdmission
{
    // Held by every review round start from its slot count to its commit, by a deploy from its final idle read to its mark, and by every change of the owner drain together with the mark, so none of them interleave.
    public const string ROUND_START_LOCK = 'watcher-review-slots';

    /**
     * @throws ReviewAdmissionUnknown
     */
    public function closedByADeploy(): bool;
}
