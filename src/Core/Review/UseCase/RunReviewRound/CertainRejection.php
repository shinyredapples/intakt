<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RunReviewRound;

use Intakt\Core\Review\Contract\ApprovalProof;
use Intakt\Core\Review\Contract\ChangeDecision;
use Intakt\Core\Review\Contract\DecidedFindings;
use Intakt\Core\Review\Contract\Decision;
use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\PanelVerdict;
use Intakt\Core\Review\Contract\QuorumPolicy;
use Intakt\Core\Review\Contract\ReviewLane;
use Intakt\Core\Review\Contract\Verdict;
use Intakt\Core\Review\Contract\VerdictStepCall;
use Intakt\Core\Review\Domain\CountedVotes;
use Intakt\Core\Review\Domain\ReviewRound;
use Intakt\Core\Review\Domain\RoundReviewer;
use Intakt\Core\Review\UseCase\ReadVerdicts\StoredVerdicts;
use Intakt\Core\Review\UseCase\ReviewChange\RoundLedgerReading;

// Judges a round that is still open by its best outcome, an approval for every answer still open, because only a rejection no answer can turn makes a substitute's review pointless.
final readonly class CertainRejection
{
    public function __construct(
        private StoredVerdicts $verdicts,
        private RoundLedgerReading $ledger,
        private ReviewedHeads $heads,
        private ChangeDecision $decision,
    ) {
    }

    // Decided by the rules the round itself will meet, so a rejection the quorum may outvote or the split may count as an approval does not take away the vote it needs; not certain without a recorded quorum, because a policy must never be guessed.
    /**
     * @param list<RoundReviewer> $panel
     */
    public function standsIn(ReviewRound $round, array $panel): bool
    {
        $votes = array_map($this->bestVoteOf(...), $panel);
        $rejections = array_filter($votes, static fn (PanelVerdict $vote): bool => Decision::Changes === $vote->verdict->verdict);
        // The quorum only beside a rejection, because reading it reads the start of every round.
        $quorum = [] === $rejections ? null : $this->ledger->quorumOf($round->id()->toRfc4122());

        if (!$quorum instanceof QuorumPolicy) {
            return false;
        }

        $asked = array_merge([], ...array_map(static fn (PanelVerdict $vote): array => $vote->verdict->findings, array_values($rejections)));

        // The split last, because it loads every round of the change.
        return Decision::Changes === $this->decision->published($this->decision->of($quorum, $votes), $asked)
            && !$this->splitMayApprove($round, $panel, $asked);
    }

    private function bestVoteOf(RoundReviewer $reviewer): PanelVerdict
    {
        return new PanelVerdict($reviewer->tier(), $this->bestVerdictOf($reviewer), ReviewLane::ofRole($reviewer->roleName()));
    }

    // A changes verdict the verdict step may still count as an approval is taken as one, because the head goes back only when a finding is left to act on.
    private function bestVerdictOf(RoundReviewer $reviewer): Verdict
    {
        $given = $this->givenBy($reviewer);

        return true === $given?->mayCountAsApproval() ? $this->approval() : $given ?? new Verdict(Decision::Blocked, [], [], []);
    }

    private function givenBy(RoundReviewer $reviewer): ?Verdict
    {
        return $reviewer->isFinished() ? $this->verdicts->ofReviewer($reviewer) : $this->approval();
    }

    private function approval(): Verdict
    {
        return new Verdict(Decision::Approve, [], [], []);
    }

    // Asked of the verdict step's own rule, because a second copy of it here could skip a substitute whose approval would have ended the round as approved.
    /**
     * @param list<RoundReviewer> $panel
     * @param list<Finding>       $asked
     */
    private function splitMayApprove(ReviewRound $round, array $panel, array $asked): bool
    {
        $proofs = $this->ledger->proofsOf($round->id()->toRfc4122());
        $votes = [];
        $codeVerdicts = [];
        $otherReviewers = [];

        foreach ($panel as $reviewer) {
            $id = $reviewer->id()->toRfc4122();
            $votes[$id] = $this->bestVerdictOf($reviewer)->verdict;

            if (ReviewLane::Code === ReviewLane::ofRole($reviewer->roleName())) {
                $proof = $proofs[$id] ?? null;
                $codeVerdicts[$id] = $proof instanceof ApprovalProof ? $this->givenBy($reviewer)?->provedBy($proof) : $this->givenBy($reviewer);
            } else {
                $otherReviewers[] = $id;
            }
        }

        $judged = DecidedFindings::of(VerdictStepCall::everyBlockingFindingActs($asked), $asked);
        $counted = new CountedVotes($votes, otherReviewers: $otherReviewers)->withSplitApproval($this->heads->positionOf($round), $codeVerdicts, $judged);

        return array_all($counted->votes, static fn (Decision $vote): bool => Decision::Approve === $vote);
    }
}
