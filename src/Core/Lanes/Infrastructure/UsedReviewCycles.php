<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Infrastructure;

use Intakt\Core\Review\Contract\ChangeRequests;

// The one count the review cycle cap reads, because the cap's choice, its put-back and a red-CI send-back must agree on how many cycles a change used: its completed review cycles plus every red-CI send-back that counted as one.
final readonly class UsedReviewCycles
{
    public function __construct(
        private ChangeRequests $requests,
        private RedCiSendBacks $redCi,
    ) {
    }

    public function of(string $project, string $change): int
    {
        return $this->requests->completedCycles($project, $change) + $this->redCi->countedCycles($project, $change);
    }
}
