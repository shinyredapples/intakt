<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\DecideRound;

use Intakt\Core\Review\Contract\RoundStalls;
use Intakt\Core\Review\Domain\RoundState;
use Symfony\Component\Uid\Uuid;

// One home for when a round without a judgment is given up on, because the owner's request and the status that shows it must agree on it: docs/architecture/handed-to-intakt.md
final readonly class UnjudgedRounds
{
    public function __construct(
        private FailedVerdictSteps $failedJudgings,
        private RoundStalls $stalls,
    ) {
    }

    // Given up on, as every other door gives up on such a round, because waiting for its judgment would keep the owner from ever being asked. By id and state, because the board reads its rounds as columns.
    public function endedUnjudged(Uuid $id, RoundState $state): bool
    {
        return RoundState::Judged !== $state && ($this->stalls->pastItsWaitCeiling($id->toRfc4122()) || $this->failedJudgings->isRecorded($id->toRfc4122()));
    }
}
