<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Infrastructure;

use Intakt\Core\Dashboard\Domain\ReviewedRound;
use Intakt\Core\Dashboard\Domain\ReworkQuestion;
use Intakt\Core\Review\Contract\LatestRoundStatus;
use Intakt\Core\Review\Contract\ReviewStatus;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class RunningRoundQuestions
{
    public function __construct(
        private ?LatestRoundStatus $statuses,
    ) {
    }

    // Asked only for a waiting status of a round the read does not show judged, because only that card needs to know where the wait comes from, and every other card costs no read of the parked questions.
    public function of(ReviewedRound $latest, ?ReviewStatus $status): ReworkQuestion
    {
        if (ReviewStatus::WaitingOnYou !== $status || $latest->isChecked()) {
            return ReworkQuestion::None;
        }

        return true === $this->statuses?->heldUpByAQuestion($latest->project, $latest->change) ? ReworkQuestion::Open : ReworkQuestion::None;
    }
}
