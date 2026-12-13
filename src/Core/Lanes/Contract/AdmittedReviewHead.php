<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Contract;

use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;

// Only the head's identity, because the queue entry and what guards its take stay inside the lane; the caller hands the same object back to ReviewLaneAdmission::takeAdmitted().
interface AdmittedReviewHead
{
    public function project(): string;

    public function change(): ChangeId;

    public function commit(): CommitId;

    // False for a head admitted by age while its CI is pending, so a caller that read the same commit finished elsewhere can refuse an admission the lane gave on another reading.
    public function admittedOnFinishedCi(): bool;
}
