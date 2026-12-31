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
use Intakt\Core\Review\Contract\SearchTarget;
use Intakt\Core\Review\Contract\Severity;
use Intakt\Core\Review\Contract\Verdict;
use Intakt\Core\Review\Contract\VerdictStepCall;
use Intakt\Core\Review\Domain\CountedVotes;
use Intakt\Core\Review\Domain\QuotesInChange;
use Intakt\Core\Review\Domain\ReviewRound;
use Intakt\Core\Review\Domain\RoundReviewer;
use Intakt\Core\Review\Infrastructure\ChangeText;
use Intakt\Core\Review\Infrastructure\UntouchedFileQuotes;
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
        private ChangeText $change,
        private UntouchedFileQuotes $untouched,
    ) {
    }

    // Decided by the rules the round itself will meet, so a rejection the quorum may outvote or the split may count as an approval does not take away the vote it needs; not certain without a recorded quorum, because a policy must never be guessed.
    /**
     * @param list<RoundReviewer> $panel
     */
    public function standsIn(ReviewRound $round, array $panel): bool
    {
        // First, because the change and the quorum are read again at every look of a waiting reviewer, and most rounds need neither.
        if (!array_any($panel, fn (RoundReviewer $reviewer): bool => Decision::Changes === $this->givenBy($reviewer)?->verdict)) {
            return false;
        }

        $votes = $this->bestVotesOf($round, $panel);
        $certain = $this->findingsOfRejections($votes);
        $quorum = [] === $certain ? null : $this->ledger->quorumOf($round->id()->toRfc4122());

        if (!$quorum instanceof QuorumPolicy) {
            return false;
        }

        // The split last, because it loads every round of the change.
        return Decision::Changes === $this->decision->published($this->decision->of($quorum, array_values($votes)), $certain)
            && !$this->splitMayApprove($round, $panel, $votes);
    }

    private function givenBy(RoundReviewer $reviewer): ?Verdict
    {
        return $reviewer->isFinished() ? $this->verdicts->ofReviewer($reviewer) : $this->approval();
    }

    private function approval(): Verdict
    {
        return new Verdict(Decision::Approve, [], [], []);
    }

    /**
     * @param list<RoundReviewer> $panel
     *
     * @return array<string, PanelVerdict>
     */
    private function bestVotesOf(ReviewRound $round, array $panel): array
    {
        $change = $this->change->of($round->diff(), $round->checkoutRoot());
        $votes = [];

        foreach ($panel as $reviewer) {
            $votes[$reviewer->id()->toRfc4122()] = new PanelVerdict($reviewer->tier(), $this->bestVerdictOf($round, $reviewer, $change), ReviewLane::ofRole($reviewer->roleName()));
        }

        return $votes;
    }

    // A changes verdict without a certain finding is taken as an approval, because the head goes back only when a finding is left to act on.
    private function bestVerdictOf(ReviewRound $round, RoundReviewer $reviewer, string $change): Verdict
    {
        $given = $this->givenBy($reviewer) ?? new Verdict(Decision::Blocked, [], [], []);

        if (Decision::Changes !== $given->verdict) {
            return $given;
        }

        $certain = array_values(array_filter($given->findings, fn (Finding $finding): bool => $this->isCertain($round, $finding, $change)));

        return [] === $certain ? $this->approval() : $given->withFindings($certain);
    }

    // Only a finding the verdict step must act on, because it may set a P3 or a finding about an unchanged line aside, refute a claim that something is missing and drop a finding by its quotes.
    private function isCertain(ReviewRound $round, Finding $finding, string $change): bool
    {
        return Severity::P3 !== $finding->severity
            && !$finding->search_target instanceof SearchTarget
            && null === new QuotesInChange()->reasonToDrop($finding, $change)
            && !$this->untouched->holds($finding, $round, $change);
    }

    /**
     * @param array<string, PanelVerdict> $votes
     *
     * @return list<Finding>
     */
    private function findingsOfRejections(array $votes): array
    {
        $rejections = array_filter($votes, static fn (PanelVerdict $vote): bool => Decision::Changes === $vote->verdict->verdict);

        return array_merge([], ...array_map(static fn (PanelVerdict $vote): array => $vote->verdict->findings, array_values($rejections)));
    }

    // Asked of the verdict step's own rule, because a second copy of it here could skip a substitute whose approval would have ended the round as approved.
    /**
     * @param list<RoundReviewer>         $panel
     * @param array<string, PanelVerdict> $best
     */
    private function splitMayApprove(ReviewRound $round, array $panel, array $best): bool
    {
        $proofs = $this->ledger->proofsOf($round->id()->toRfc4122());
        $votes = array_map(static fn (PanelVerdict $vote): Decision => $vote->verdict->verdict, $best);
        $codeVerdicts = [];
        $otherReviewers = [];

        foreach ($panel as $reviewer) {
            $id = $reviewer->id()->toRfc4122();

            if (ReviewLane::Code === ReviewLane::ofRole($reviewer->roleName())) {
                $proof = $proofs[$id] ?? null;
                $codeVerdicts[$id] = $proof instanceof ApprovalProof ? $this->givenBy($reviewer)?->provedBy($proof) : $this->givenBy($reviewer);
            } else {
                $otherReviewers[] = $id;
            }
        }

        $certain = $this->findingsOfRejections($best);
        $judged = DecidedFindings::of(VerdictStepCall::everyBlockingFindingActs($certain), $certain);
        $counted = new CountedVotes($votes, otherReviewers: $otherReviewers)->withSplitApproval($this->heads->positionOf($round), $codeVerdicts, $judged);

        return array_all($counted->votes, static fn (Decision $vote): bool => Decision::Approve === $vote);
    }
}
