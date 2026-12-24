<?php

declare(strict_types=1);

namespace Intakt\Core\ReviewerForLoop\Infrastructure;

use Intakt\Core\Review\Contract\ChangeDecision;
use Intakt\Core\Review\Contract\Decision;
use Intakt\Core\Review\Contract\ReviewStarted;
use Intakt\Core\Review\Contract\VerdictReceived;
use Intakt\Core\Review\Contract\VerdictStepDone;
use Intakt\Core\ReviewerForLoop\Contract\ProjectMode;

final readonly class LoopRounds
{
    public function __construct(
        private ChangeDecision $decision,
    ) {
    }

    // The published verdict, because that is what the loop acts on; null when the loop got none or the ledger cannot tell which.
    /**
     * @param array<string, VerdictReceived> $verdicts
     */
    public function outcomeOf(ReviewStarted $started, array $verdicts, VerdictStepDone $judged): ?Decision
    {
        return $this->countForTheLoop($verdicts) ? $this->decision->publishedFromRows($started, $verdicts, $judged) : null;
    }

    // By the mode each verdict was recorded with, because in any other mode Intakt keeps its review of the loop's head to itself and the loop decides without it.
    /**
     * @param array<string, VerdictReceived> $verdicts
     */
    private function countForTheLoop(array $verdicts): bool
    {
        return array_any($verdicts, static fn (VerdictReceived $verdict): bool => ProjectMode::ReviewerForLoop === $verdict->mode);
    }
}
