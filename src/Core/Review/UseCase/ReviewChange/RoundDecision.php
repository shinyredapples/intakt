<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\ReviewChange;

use Intakt\Core\Review\Contract\ChangeDecision;
use Intakt\Core\Review\Contract\Decision;
use Intakt\Core\Review\Contract\PanelVerdict;
use Intakt\Core\Review\Contract\QuorumPolicy;
use Intakt\Core\Review\Contract\ReplayMark;
use Intakt\Core\Review\Contract\ReviewLane;
use Intakt\Core\Review\Contract\Verdict;
use Intakt\Core\Review\Domain\ReviewRound;
use Intakt\Core\Review\Domain\RoundReviewer;
use Intakt\Core\Review\UseCase\ReadVerdicts\StoredVerdicts;

// The one place a round is decided from its quorum and counted votes, so intakt:review, the verdict the loop publishes and the reviewed-head budget never decide one round two ways.
final readonly class RoundDecision
{
    public function __construct(
        private StoredVerdicts $verdicts,
        private RoundLedgerReading $ledger,
        private ChangeDecision $decision,
    ) {
    }

    // The judge step passes the votes it is counting, because they are recorded only with its own judge transition; every later reader takes the recorded ones.
    /**
     * @param array<string, Decision>|null $counted
     *
     * @return list<PanelVerdict>
     */
    public function votesOf(ReviewRound $round, ?array $counted = null): array
    {
        $counted ??= $this->ledger->votesOf($round->id()->toRfc4122());

        return array_map(fn (RoundReviewer $reviewer): PanelVerdict => $this->voteOf($reviewer, $counted), $round->reviewers());
    }

    // A replay plays a recorded review back, so its votes were never given on this head and help no quorum; the quorum the round started with decides unless the caller holds the panel's own, and a round without one cannot be decided.
    /**
     * @param list<PanelVerdict> $votes
     */
    public function of(ReviewRound $round, array $votes, ?QuorumPolicy $quorum = null): Decision
    {
        if (ReplayMark::Replay === $round->replayMark()) {
            return Decision::Blocked;
        }

        $quorum ??= $this->ledger->quorumOf($round->id()->toRfc4122());

        return $quorum instanceof QuorumPolicy ? $this->decision->of($quorum, $votes) : Decision::Blocked;
    }

    // A reviewer without a verdict votes as blocked, so a failed review can never help a quorum; a verdict counts as the judge step counted it, and as it was given when that step counted no vote for it (a round judged before votes were counted).
    /**
     * @param array<string, Decision> $counted
     */
    private function voteOf(RoundReviewer $reviewer, array $counted): PanelVerdict
    {
        $given = $this->verdicts->ofReviewer($reviewer)?->verdict;
        $vote = $given instanceof Decision ? $counted[$reviewer->id()->toRfc4122()] ?? $given : Decision::Blocked;

        return new PanelVerdict($reviewer->tier(), new Verdict($vote, [], [], []), ReviewLane::ofRole($reviewer->roleName()));
    }
}
