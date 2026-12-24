<?php

declare(strict_types=1);

namespace Intakt\Core\ReviewerForLoop\Infrastructure;

use Intakt\Core\Ai\Contract\Tier;
use Intakt\Core\Review\Contract\ChangeDecision;
use Intakt\Core\Review\Contract\Decision;
use Intakt\Core\Review\Contract\PanelVerdict;
use Intakt\Core\Review\Contract\QuorumPolicy;
use Intakt\Core\Review\Contract\ReviewLane;
use Intakt\Core\Review\Contract\ReviewStarted;
use Intakt\Core\Review\Contract\Severity;
use Intakt\Core\Review\Contract\Verdict;
use Intakt\Core\Review\Contract\VerdictReceived;
use Intakt\Core\Review\Contract\VerdictStepDone;
use Intakt\Core\Review\Contract\VerdictStepDoneFinding;
use Intakt\Core\ReviewerForLoop\Contract\ProjectMode;

final readonly class LoopRounds
{
    public function __construct(
        private ChangeDecision $decision,
    ) {
    }

    // By the mode each verdict was recorded with, because in any other mode Intakt keeps its review of the loop's head to itself and the loop decides without it.
    /**
     * @param array<string, VerdictReceived> $verdicts
     */
    public function countForTheLoop(array $verdicts): bool
    {
        return array_any($verdicts, static fn (VerdictReceived $verdict): bool => ProjectMode::ReviewerForLoop === $verdict->mode);
    }

    // Decided as the published verdict is, an open P1 under an approval included, because that verdict is what the loop acts on; a round without a recorded quorum has no outcome.
    /**
     * @param array<string, VerdictReceived> $verdicts
     */
    public function asksForChanges(ReviewStarted $started, array $verdicts, VerdictStepDone $judged): bool
    {
        if (!$started->quorum instanceof QuorumPolicy) {
            return false;
        }

        return match ($this->decision->of($started->quorum, $this->votesOf($started, $verdicts, $judged))) {
            Decision::Changes => true,
            Decision::Approve => array_any($judged->findings, static fn (VerdictStepDoneFinding $finding): bool => Severity::P1 === $finding->severity && $judged->act->contains($finding->id)),
            Decision::Blocked => false,
        };
    }

    // A reviewer without a verdict votes as blocked, because a failed review must not help a quorum.
    /**
     * @param array<string, VerdictReceived> $verdicts
     *
     * @return list<PanelVerdict>
     */
    private function votesOf(ReviewStarted $started, array $verdicts, VerdictStepDone $judged): array
    {
        $given = array_map(static fn (VerdictReceived $verdict): PanelVerdict => new PanelVerdict($verdict->tier, new Verdict($judged->votes[$verdict->reviewer] ?? $verdict->decision, [], [], []), ReviewLane::ofRole($verdict->role)), array_values($verdicts));
        $missing = array_fill(0, max(0, $started->reviewers - count($given)), new PanelVerdict(Tier::Standard, new Verdict(Decision::Blocked, [], [], [])));

        return [...$given, ...$missing];
    }
}
