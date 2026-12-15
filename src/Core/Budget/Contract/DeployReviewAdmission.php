<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Contract;

use Closure;

// Read by a review round's start while it holds the round-start lock, because a deploy closes admission under that same lock in the step that finds the install idle, so no round can start between that finding and the deploy's end.
interface DeployReviewAdmission
{
    // Held by every review round start from its slot count to its commit, by a deploy from its final idle read to its mark, and by every change of the owner drain together with the mark, so none of them interleave.
    public const string ROUND_START_LOCK = 'watcher-review-slots';

    /**
     * @throws ReviewAdmissionUnknown
     */
    public function closedByADeploy(): bool;

    // For a round start that counts no slots (the escalation re-review, the dashboard's button), so it reads the mark under the same lock as the watcher's start; the lock is tried without waiting, because the caller may hold a change's lock that a round start holding this one waits for.
    /**
     * @template T
     *
     * @param Closure(): T $start
     *
     * @return T
     *
     * @throws ReviewAdmissionClosed
     */
    public function startWhileOpen(Closure $start): mixed;
}
