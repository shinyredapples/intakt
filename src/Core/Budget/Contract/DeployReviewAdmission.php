<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Contract;

use Closure;

// Read by a review round's start while it holds the round-start lock, because a deploy closes admission under that same lock in the step that finds the install idle, so no round can start between that finding and the deploy's end.
interface DeployReviewAdmission
{
    // Held by every review round start from its slot count to its commit, by a queued build only while it asks whether it may start, by a deploy from its final idle read to its mark, and by every change of the owner drain together with the mark, so none of them interleave.
    public const string ROUND_START_LOCK = 'watcher-review-slots';

    /**
     * @throws ReviewAdmissionUnknown
     */
    public function closedByADeploy(): bool;

    // For a queued build, which asks with an empty start once it holds its claim's running marker, and for a round start that counts no slots (the escalation re-review, the dashboard's button, a local review from the CLI, the MCP tool or the bench), so it reads the mark under the same lock as the watcher's start. A round start's caller wraps its whole start, database transaction included, so the lock is released only after the round has committed and a deploy's final idle read that comes next sees it. The lock is tried without waiting, as the watcher's is, so a start never queues behind another start or a deploy's idle read.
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

    // For the watcher's start, which takes the round-start lock itself to count the slots and reads the mark under it: a start nested in it (the local review that opens the round) is admitted under that hold instead of trying the lock again, which the same process would find busy.
    /**
     * @template T
     *
     * @param Closure(): T $start
     *
     * @return T
     */
    public function startUnderAHeldRoundStartLock(Closure $start): mixed;
}
