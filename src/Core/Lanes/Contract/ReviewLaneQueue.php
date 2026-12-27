<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Contract;

use Doctrine\DBAL\Exception;
use Intakt\Core\Merge\Contract\LandingNotChanged;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\OpenChange;

interface ReviewLaneQueue
{
    // A failed write throws, and the watcher keeps the head pending and tries again on its next tick; so does a failed release of the change's older head from landing. Called once per push and outside a caller's transaction, because the queue treats the same head queued after its review as a new turn and retries a lost insert on its own connection.
    /**
     * @throws Exception
     * @throws LandingNotChanged
     */
    public function queue(string $project, ChangeId $change, CommitId $head): void;

    // After each listing, from all its open pull requests, so a failed release is tried again on the next one. Returns the listed heads that are a landing turn's prepared merge of main, which keep the approved head's verdicts and approval, so the caller does not wait on them as new heads.
    /**
     * @param list<OpenChange> $open
     *
     * @return list<OpenChange>
     *
     * @throws LandingNotChanged
     */
    public function releaseClosed(string $project, array $open): array;

    // A stale round must preserve an entry that is already queued, so a newer head queued meanwhile is never replaced. An entry of this same commit that is not due is made due now, because the caller read its CI finished; a hand-over is kept. Callers must run it inside the guard that the change is still open (the watcher's pending row lock, `PendingHeads::whileStillPending()`), in one transaction, because this write does not check that the pull request is open and a listing that closed it meanwhile must not find it queued again.
    /**
     * @throws Exception
     */
    public function requeueUnlessSuperseded(string $project, ChangeId $change, CommitId $head): void;

    // For a red or cancelled head sent back: clears the finished mark, which would otherwise hold the install-wide review cap, of exactly this commit, so a newer head keeps its mark. The entry stays due (one a failed boot parked is due now), because the lane's own look at red CI sends the head back with its failed-job count, and one whose count could not be read stays queued for the next look. A failed write throws and the watcher settles the head again.
    /**
     * @throws Exception
     */
    public function clearFinishedMarkOfRedHead(string $project, ChangeId $change, CommitId $head): void;

    // For a head that failed to boot, before any review round or after one started (whose approval the watcher withdraws as well): clears the finished mark of exactly this commit and parks the entry a year (until a push), and the same write hands the head back to the Maintainer with the boot's redacted reason (`intakt:lanes:handed-over` lists it), so it never waits parked without an owner. A change without any entry gets this parked one, because a round start takes the head's entry; an entry of a newer head is left alone. Callers must run it inside the guard that the head is still the pull request's pending one, like `requeueUnlessSuperseded()`, because this write does not check that the pull request is open or that the head did not move while it booted. A push replaces the entry and its reason; a failed write throws and the watcher settles the head again.
    /**
     * @throws Exception
     */
    public function handBackFailedBoot(string $project, OpenChange $head, string $reason): void;

    // For a head that waits only because main could not be booted: its entry stops holding the install-wide review cap, because no reviewer can move it, and keeps its finished mark and due time, so it keeps its place. Only the entry of exactly this commit; a change without one gets none. It lasts until endWaitForMain(), a push or a round start.
    /**
     * @throws Exception
     */
    public function startWaitForMain(string $project, OpenChange $head): void;

    // For every other look at a head, whatever it found, so a wait that is over never keeps a head out of the review cap. Changes nothing for a head that did not wait.
    /**
     * @throws Exception
     */
    public function endWaitForMain(string $project, OpenChange $head): void;
}
