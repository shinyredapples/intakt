<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Contract;

use Closure;
use Doctrine\DBAL\Exception;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use NoDiscard;

interface ReviewLaneAdmission
{
    // Looks only at the due heads of the given changes of the project, so another project's heads get no CI read here, and a caller that admits the changes it holds never chooses again a head another caller's start is taking. At most the caller's free review slots are admitted, in the order returned: a confirmed blocker first, then finished CI, then pending CI by age; with none free, none is. The heads stay queued until takeAdmitted() takes each, and an empty list means none is admitted now.
    /**
     * @param list<ChangeId> $changes
     *
     * @return list<AdmittedReviewHead>
     */
    #[NoDiscard]
    public function admit(string $project, array $changes, int $freeSlots): array;

    // Called inside the caller's open transaction on the install's database connection, so the head leaves the queue only when that transaction commits; outside one it throws. False when a push replaced the entry, a hand-over holds it, a newer look changed its CI or a later admission chose it again; then the caller starts no round for it. Only an object admit() returned is accepted.
    #[NoDiscard]
    public function takeAdmitted(AdmittedReviewHead $admitted): bool;

    // Runs the round start, whose transaction calls takeAdmitted(), while the change's verdict publications are held, because a request for changes published since the admission counted may have used the change's last review cycle. A change that ran out has its head handed over instead and the start does not run; while a publication is under way the start does not run either, and the head stays due for a later tick. Only an object admit() returned is accepted.
    /**
     * @param Closure(): void $start
     */
    public function startWithCyclesLeft(AdmittedReviewHead $admitted, Closure $start): void;

    // For an admitted head that waits only because main could not be booted: its entry stops holding the install-wide review cap, because no reviewer can move it, and keeps its finished mark and due time, so it keeps its place. Writes nothing once a push replaced the entry (also by the same commit pushed again) or a later look at it started, because that entry and that look decide for themselves. It lasts until endWaitForMain(), a later look that does not admit the head, a push or a round start. Only an object admit() returned is accepted.
    /**
     * @throws Exception
     */
    public function startWaitForMain(AdmittedReviewHead $admitted): void;

    // For an admitted head whose boot ended in any other way, so a wait that is over never keeps a head out of the review cap; guarded like startWaitForMain(). A head admit() looked at and left out needs no call, because admit() ends its wait.
    /**
     * @throws Exception
     */
    public function endWaitForMain(AdmittedReviewHead $admitted): void;

    // True only while the entry of exactly this commit is handed over, because admit() never admits it then and a caller that reads its CI for a round would read it in vain until a push, a close or the Maintainer's return.
    /**
     * @throws Exception
     */
    #[NoDiscard]
    public function handedOver(string $project, ChangeId $change, CommitId $head): bool;
}
