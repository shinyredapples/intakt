<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\DecideRound;

use Closure;
use Intakt\Core\Review\Contract\ApprovalProof;
use Intakt\Core\Review\Contract\BudgetOutcome;
use Intakt\Core\Review\Contract\ChangeDecision;
use Intakt\Core\Review\Contract\ChangeUnderReview;
use Intakt\Core\Review\Contract\Checkout;
use Intakt\Core\Review\Contract\CheckoutNotADirectory;
use Intakt\Core\Review\Contract\DecidedFindings;
use Intakt\Core\Review\Contract\Decision;
use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\PanelVerdict;
use Intakt\Core\Review\Contract\ReviewLane;
use Intakt\Core\Review\Contract\SearchTargetKind;
use Intakt\Core\Review\Contract\Verdict;
use Intakt\Core\Review\Contract\VerdictStepDone;
use Intakt\Core\Review\Domain\CountedVote;
use Intakt\Core\Review\Domain\CountedVotes;
use Intakt\Core\Review\Domain\MissingFileOrTestClaim;
use Intakt\Core\Review\Domain\ReviewedHeadBudget;
use Intakt\Core\Review\Domain\ReviewRound;
use Intakt\Core\Review\Domain\RoundState;
use Intakt\Core\Review\Domain\TrackedFinding;
use Intakt\Core\Review\Infrastructure\AddedLinesInCheckout;
use Intakt\Core\Review\Infrastructure\ChangeText;
use Intakt\Core\Review\Infrastructure\CheckedOutFile;
use Intakt\Core\Review\Infrastructure\DeclarationSearch;
use Intakt\Core\Review\Infrastructure\DeclaredNames;
use Intakt\Core\Review\Infrastructure\DeclaredTests;
use Intakt\Core\Review\Infrastructure\DiffHunks;
use Intakt\Core\Review\Infrastructure\DiffPaths;
use Intakt\Core\Review\Infrastructure\ScopedFindings;
use Intakt\Core\Review\Infrastructure\SoughtName;
use Intakt\Core\Review\UseCase\HandBudgetHeadToLanding\BudgetHandOffs;
use Intakt\Core\Review\UseCase\ReadVerdicts\StoredVerdicts;
use Intakt\Core\Review\UseCase\ReviewChange\RoundDecision;
use Intakt\Core\Review\UseCase\ReviewChange\RoundLedgerReading;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewedHeads;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewRounds;
use Intakt\Core\Review\UseCase\RunReviewRound\RoundLedger;
use Intakt\Core\Review\UseCase\RunReviewRound\StoredFindings;
use Intakt\Core\Review\UseCase\SettleRejectedFindings\RejectedFindings;
use Intakt\Core\Review\UseCase\SettleRejectedFindings\SettleRejectedFinding;
use Intakt\Core\Watcher\Contract\ReviewRoundEnds;

final readonly class DecidedRounds
{
    private RoundDecision $roundDecision;
    private ReviewedHeads $reviewedHeads;

    public function __construct(
        private ReviewRounds $rounds,
        private StoredFindings $findings,
        private RoundLedger $ledger,
        private ChangeText $change,
        private DiffHunks $hunks,
        private AddedLinesInCheckout $addedLines,
        private DiffPaths $paths,
        private StoredVerdicts $verdicts,
        private FailedVerdictSteps $failedJudgings,
        private RecordRecurringP1s $recurringP1s,
        private RejectedFindings $rejected,
        private RoundLedgerReading $judgedRounds,
        private ChangeDecision $decision,
        private ReviewRoundEnds $ends,
        private BudgetHandOffs $handOffs,
        private ScopedFindings $scoped = new ScopedFindings(),
    ) {
        $this->roundDecision = new RoundDecision($verdicts, $judgedRounds, $decision);
        $this->reviewedHeads = new ReviewedHeads($rounds, $judgedRounds);
    }

    /**
     * @return list<string>
     */
    public function filesOf(ReviewRound $round): array
    {
        return $this->paths->in($round->diff());
    }

    /**
     * @return list<array{string, int, int}>
     */
    public function hunksOf(ReviewRound $round): array
    {
        return $this->hunks->in($round->diff());
    }

    /**
     * @return list<array{string, int, string}>
     */
    public function addedLinesOf(ReviewRound $round): array
    {
        return $this->addedLines->of($round->diff(), $round->checkoutRoot());
    }

    // Null for a round judged already or whose failed judging is recorded, so a redelivered message asks the model nothing.
    public function toJudge(string $roundId): ?ReviewRound
    {
        $round = $this->rounds->stored($roundId);

        return RoundState::Judged === $round->state() || $this->failedJudgings->isRecorded($roundId) ? null : $round;
    }

    /**
     * @return list<Finding>
     */
    public function findingsOf(ReviewRound $round): array
    {
        return $this->findings->reportedIn($round);
    }

    /**
     * @return list<Verdict>
     */
    public function verdictsOf(ReviewRound $round): array
    {
        return array_map(static fn (PanelVerdict $given): Verdict => $given->verdict, $this->verdicts->of($round));
    }

    // Worked out from the task, the diff and the rounds already stored, as the reviewer step lowered them, so nothing new is stored.
    /**
     * @param list<Finding> $findings
     *
     * @return list<string>
     */
    public function movedClaimIdsOf(ReviewRound $round, array $findings): array
    {
        $change = new ChangeUnderReview($round->project(), $round->task(), $round->diff());
        $previous = $this->scoped->previousOf($this->rounds->changesUnderReviewBefore($round));
        $recorded = array_map(static fn (TrackedFinding $tracked): Finding => $tracked->latest->withId($tracked->id), $this->findings->recordedBefore($round));

        return $this->scoped->movedClaimIdsOf($this->scoped->outOfScope($change, $recorded, $previous), $findings);
    }

    // Uncertain when the round's checkout is gone, because only a declaration read in the head may refute a claim.
    public function declarationOf(ReviewRound $round, SoughtName $sought, ?string $citedPath): DeclarationSearch
    {
        try {
            $checkout = new Checkout($round->checkoutRoot());
        } catch (CheckoutNotADirectory) {
            return DeclarationSearch::Uncertain;
        }

        return DeclaredNames::find($checkout, $sought, $citedPath ?? '');
    }

    // Uncertain when the round's checkout is gone, because only the head's own files and tests may refute a claim.
    public function targetOf(ReviewRound $round, MissingFileOrTestClaim $claim): DeclarationSearch
    {
        try {
            $checkout = new Checkout($round->checkoutRoot());
        } catch (CheckoutNotADirectory) {
            return DeclarationSearch::Uncertain;
        }

        return SearchTargetKind::File === $claim->kind ? CheckedOutFile::existenceOf($checkout, $claim->target) : DeclaredTests::find($checkout, $claim->target, $claim->testKind);
    }

    public function changeOf(ReviewRound $round): string
    {
        return $this->change->of($round->diff(), $round->checkoutRoot());
    }

    // Checked again under the round's lock, because another worker may have judged the round while this one waited for the model, or recorded its judging as failed for good and queued its publication already, before a restart handed the judging out again; false then, so the caller announces only a judge transition that committed. The settlements are queued in the same transaction on the Doctrine queue, so they commit with the judge transition: a failure after it cannot lose them, and a redelivery that finds the round judged has nothing left to send. The round's review slot is freed in it too, so it is free exactly when the verdict commits.
    /**
     * @param list<SettleRejectedFinding> $settle
     */
    public function record(ReviewRound $round, DecidedFindings $judged, array $settle = []): bool
    {
        return $this->recordOnce($round, function (ReviewRound $locked) use ($judged, $settle): ?BudgetOutcome {
            $votes = $this->votesOf($locked, $judged);
            $this->ledger->judgeDone($locked, $judged, $votes);
            $this->recurringP1s->of($locked);
            $this->rejected->send(...$settle);

            return $votes->budget;
        });
    }

    // Without the settlements and the recurring P1s, because the round that gave the decision settled both.
    public function recordKept(ReviewRound $round, VerdictStepDone $kept): bool
    {
        return $this->recordOnce($round, function () use ($kept): ?BudgetOutcome {
            $this->ledger->judgeKept($kept);

            return $kept->budget;
        });
    }

    /**
     * @param Closure(ReviewRound): ?BudgetOutcome $decide
     */
    private function recordOnce(ReviewRound $round, Closure $decide): bool
    {
        $recorded = false;
        $this->rounds->withLockedRound($round->id(), function (ReviewRound $locked) use ($decide, &$recorded): void {
            $this->findings->lockChangeOf($locked);

            if (!$this->failedJudgings->isRecorded($locked->id()->toRfc4122()) && $this->findings->markJudged($locked)) {
                if (BudgetOutcome::Merge === $decide($locked)) {
                    $this->handOffs->queue($locked);
                }

                $this->ends->ended($locked->id()->toRfc4122());
                $recorded = true;
            }
        });

        return $recorded;
    }

    // Counted once, with the judgement, and recorded with it, so every reader of the round counts the same votes and the same open P2s.
    private function votesOf(ReviewRound $round, DecidedFindings $judged): CountedVotes
    {
        // Closed findings too, because a repeat opens one again under its id, so the vote of every reviewer that repeats it must find it there.
        $earlier = array_map(static fn (TrackedFinding $tracked): string => $tracked->id, $this->findings->recordedBefore($round));
        $counted = new CountedVote($this->findings->reportedIn($round), $earlier, $judged);
        $votes = [];
        $codeVerdicts = [];
        $otherReviewers = [];
        $proofs = $this->judgedRounds->proofsOf($round->id()->toRfc4122());

        foreach ($round->reviewers() as $reviewer) {
            $verdict = $this->withProof($this->verdicts->ofReviewer($reviewer), $proofs[$reviewer->id()->toRfc4122()] ?? null);

            if ($verdict instanceof Verdict) {
                $votes[$reviewer->id()->toRfc4122()] = $counted->of($verdict);
            }

            if (ReviewLane::Code === ReviewLane::ofRole($reviewer->roleName())) {
                $codeVerdicts[$reviewer->id()->toRfc4122()] = $verdict;
            } else {
                $otherReviewers[] = $reviewer->id()->toRfc4122();
            }
        }

        $reviewedHead = $this->reviewedHeads->positionOf($round);
        $counted = new CountedVotes($votes, otherReviewers: $otherReviewers)->withSplitApproval($reviewedHead, $codeVerdicts, $judged);

        return $this->asksForChanges($round, $counted, $judged) ? $counted->withBudget(new ReviewedHeadBudget()->outcomeOfRejection($reviewedHead, $judged)) : $counted;
    }

    // With the proof the ledger recorded, because a stored verdict reads back without one and both the split and a set-aside blocking finding count only a proven dissent.
    private function withProof(?Verdict $verdict, ?ApprovalProof $proof): ?Verdict
    {
        return $proof instanceof ApprovalProof ? $verdict?->provedBy($proof) : $verdict;
    }

    // The outcome the loop publishes, over the votes this step is counting, because only a rejection spends the budget: the RoundDecision the published verdict uses, and an approval whose act list holds a P1, which LoopReviewComment::verdict() publishes as changes. Only with a Code vote that is not blocked, because a head no Code reviewer judged is no reviewed head.
    private function asksForChanges(ReviewRound $round, CountedVotes $counted, DecidedFindings $judged): bool
    {
        $votes = $this->roundDecision->votesOf($round, $counted->votes);
        $published = $this->decision->published($this->roundDecision->of($round, $votes), $judged->actList);

        return Decision::Changes === $published
            && array_any($votes, static fn (PanelVerdict $vote): bool => ReviewLane::Code === $vote->lane && Decision::Blocked !== $vote->verdict->verdict);
    }
}
