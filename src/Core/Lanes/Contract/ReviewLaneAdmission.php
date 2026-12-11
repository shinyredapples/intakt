<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Contract;

use NoDiscard;

interface ReviewLaneAdmission
{
    // Looks only at the project's due heads, so another project's heads get no CI read here. No review slot count exists yet, so every due head the admission rules let in is admitted, finished CI first, then pending CI by age. The heads stay queued until takeAdmitted() takes each, and an empty list means none is admitted now.
    /**
     * @return list<AdmittedReviewHead>
     */
    #[NoDiscard]
    public function admit(string $project): array;

    // Called inside the caller's open transaction on the install's database connection, so the head leaves the queue only when that transaction commits; outside one it throws. False when a push replaced the entry, a hand-over holds it, a newer look changed its CI or a later admission chose it again; then the caller starts no round for it. Only an object admit() returned is accepted.
    #[NoDiscard]
    public function takeAdmitted(AdmittedReviewHead $admitted): bool;
}
