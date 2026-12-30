<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\PublishVerdict;

use Intakt\Core\Review\Contract\ChangeDecision;
use Intakt\Core\Review\Contract\Decision;
use Intakt\Core\Review\Contract\DroppedFinding;
use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\FindingIds;
use Intakt\Core\Review\Contract\PanelVerdict;
use Intakt\Core\Review\Contract\ReplayMark;
use Intakt\Core\Review\Contract\Severity;
use Intakt\Core\Review\Contract\Verdict;
use Intakt\Core\Review\Contract\WithdrawalCause;
use Intakt\Core\Review\Domain\OwnerFindings;
use Intakt\Core\Review\Domain\ReviewRound;
use Intakt\Core\Review\Domain\RoundReviewer;
use Intakt\Core\Review\Domain\RoundState;
use Intakt\Core\Review\UseCase\ReadVerdicts\StoredVerdicts;
use Intakt\Core\Review\UseCase\ReviewChange\RoundDecision;
use Intakt\Core\Review\UseCase\ReviewChange\RoundLedgerReading;
use Intakt\Core\Review\UseCase\RunReviewRound\StoredFindings;
use Intakt\Plugin\Forge\Contract\CommentBodies;
use Intakt\Plugin\Forge\Contract\HeadStatus;
use Intakt\Plugin\Forge\Contract\PublishedVerdict;
use Intakt\Plugin\Forge\Contract\ReviewToken;

// Decided like intakt:review decides, from the quorum and the stored verdicts alone, so the loop gets the outcome the panel's policy gives.
final readonly class VerdictForTheLoop
{
    private const string UNREVIEWED = 'Intakt could not review this head.';

    private RoundDecision $decision;

    public function __construct(
        private StoredVerdicts $verdicts,
        private StoredFindings $findings,
        private RoundLedgerReading $ledger,
        ChangeDecision $decision,
    ) {
        $this->decision = new RoundDecision($verdicts, $ledger, $decision);
    }

    public function of(ReviewRound $round): PublishedVerdict
    {
        return $this->publicationOf($round)->verdict;
    }

    // The owner findings from the act list the comment publishes, so the record never tells the owner more or less than the pull request shows.
    public function publicationOf(ReviewRound $round): LoopPublication
    {
        // Before any vote is read, because a replay plays a recorded review back, so its votes were never given on this head and must never reach the forge as a verdict; before the stale mark too, because a replay was never published as a review, so it has nothing to withdraw.
        if (ReplayMark::Replay === $round->replayMark()) {
            return $this->withoutFindings(new PublishedVerdict($round->identity()->commits->head, HeadStatus::Error, 'Intakt does not count a replay as a review of this head.', null, $this->tokenOf($round)));
        }

        // Before any vote is read, because the head was refused after the round started (it failed to boot, or its CI turned red or was cancelled), so an approval queued earlier must never reach the forge as a success; the withdrawal names no findings, so none stay open for the owner once the forge takes it.
        if ($round->hasStaleVerdicts()) {
            return $this->withoutFindings(new PublishedVerdict($round->identity()->commits->head, HeadStatus::Failure, $this->withdrawalOf($round->staleCause()), null, $this->tokenOf($round)));
        }

        return $this->reviewOf($round);
    }

    // From the round's own act list by the rule publicationOf() publishes with, for a round the forge took before migration Version20261213100000 (issue #5046). Whatever the stale mark says, because the pull request still shows the review until the forge takes the withdrawal, which records none.
    public function recoveredOwnerFindingsOf(ReviewRound $round): OwnerFindings
    {
        return ReplayMark::Replay === $round->replayMark() ? OwnerFindings::None : $this->reviewOf($round)->ownerFindings;
    }

    // Of a round in any state, because a reviewer's objection stands also when the round was never judged.
    public function asksForChanges(ReviewRound $round): bool
    {
        return $this->anySeatAsksForChanges($this->decision->votesOf($round));
    }

    // The status alone, because a comment that would leak a secret must not reach the forge in any form; not repeated, because the round stays unrecorded and every later look at it ends here again.
    public function unpublishable(ReviewRound $round): PublishedVerdict
    {
        return new PublishedVerdict($round->identity()->commits->head, HeadStatus::Error, 'Intakt could not publish its review of this head.', null, $this->tokenOf($round))->withoutRepeatingItsStatus();
    }

    // The round's id, so a retried publication finds the comment an earlier attempt posted.
    private function tokenOf(ReviewRound $round): ReviewToken
    {
        return new ReviewToken($round->id()->toRfc4122());
    }

    private function withoutFindings(PublishedVerdict $verdict): LoopPublication
    {
        return new LoopPublication($verdict, OwnerFindings::None);
    }

    // The cause said apart, because the owner reruns a cancelled CI run but fixes a failed check.
    private function withdrawalOf(WithdrawalCause $cause): string
    {
        return match ($cause) {
            WithdrawalCause::CiCancelled => 'Intakt withdrew its review: the CI run was cancelled and no newer run replaced it.',
            WithdrawalCause::FailedCheck => 'Intakt withdrew its review: this head failed a check after its round started (boot or CI).',
            WithdrawalCause::TextRewritten => 'Intakt withdrew its review: the pull request text changed after this head was reviewed, so the head is reviewed again.',
        };
    }

    private function reviewOf(ReviewRound $round): LoopPublication
    {
        // Not reviewed, because only a judging that failed for good publishes a round before its judge transition, so the round has no act list.
        if (RoundState::Judged !== $round->state()) {
            return $this->withoutFindings($this->unreviewed($round));
        }

        $votes = $this->decision->votesOf($round);
        $decision = $this->decision->of($round, $votes);
        if (Decision::Blocked === $decision) {
            return $this->withoutFindings($this->blockedOf($round, $votes));
        }

        $head = $round->identity()->commits->head;
        $comment = $this->commentOf($round, $decision, $votes);

        // From the comment's verdict, not the decision, so the status and the comment never tell the loop two outcomes.
        $verdict = Decision::Approve === $comment->verdict()
            ? new PublishedVerdict($head, HeadStatus::Success, 'Intakt approves this head.', $comment->text(), $this->tokenOf($round), new CommentBodies(), $comment->openP2Section())
            : new PublishedVerdict($head, HeadStatus::Failure, 'Intakt asks for changes on this head.', $comment->text(), $this->tokenOf($round));

        return new LoopPublication($verdict, $comment->ownerFindings(), $this->anySeatAsksForChanges($votes));
    }

    private function unreviewed(ReviewRound $round): PublishedVerdict
    {
        return new PublishedVerdict($round->identity()->commits->head, HeadStatus::Error, self::UNREVIEWED, null, $this->tokenOf($round));
    }

    // The dropped findings or each reviewer's reason in the comment, because an error alone leaves the loop and the owner guessing why the round has no verdict (issues #6274 and #5192); still an error with no verdict block, so the loop counts no outcome from it and its retry applies.
    /**
     * @param list<PanelVerdict> $votes
     */
    private function blockedOf(ReviewRound $round, array $votes): PublishedVerdict
    {
        $head = $round->identity()->commits->head;
        $reasons = array_values(array_filter(array_map($this->verdicts->reasonOf(...), $round->reviewers()), is_string(...)));
        $dropped = $this->dropsThatLeftNoVerdict($round, $votes);

        return match (true) {
            [] !== $dropped => new PublishedVerdict($head, HeadStatus::Error, self::UNREVIEWED, LoopReviewComment::allDroppedTextOf($head, $dropped, $reasons), $this->tokenOf($round)),
            $this->noSeatVoted($votes) => new PublishedVerdict($head, HeadStatus::Error, self::UNREVIEWED, LoopReviewComment::blockedTextOf($head, $reasons), $this->tokenOf($round)),
            default => $this->unreviewed($round),
        };
    }

    // Empty unless no finding was kept and a request for changes lost its vote that way, because a failed review can leave a round without a verdict beside an approval whose own note was dropped.
    /**
     * @param list<PanelVerdict> $votes
     *
     * @return list<DroppedFinding>
     */
    private function dropsThatLeftNoVerdict(ReviewRound $round, array $votes): array
    {
        $judged = $this->ledger->judgeDoneOf($round->id()->toRfc4122());
        if ([] !== ($judged->findings ?? [])) {
            return [];
        }

        $lostVotes = array_filter(array_map($this->lostItsRequestForChanges(...), $round->reviewers(), $votes));

        return [] === $lostVotes ? [] : $judged->dropped ?? [];
    }

    private function lostItsRequestForChanges(RoundReviewer $reviewer, PanelVerdict $vote): bool
    {
        $given = $this->verdicts->ofReviewer($reviewer);

        return $given instanceof Verdict && Decision::Changes === $given->verdict && !$given->isFailedReview() && Decision::Blocked === $vote->verdict->verdict;
    }

    /**
     * @param list<PanelVerdict> $votes
     */
    private function noSeatVoted(array $votes): bool
    {
        return array_all($votes, static fn (PanelVerdict $vote): bool => Decision::Blocked === $vote->verdict->verdict);
    }

    /**
     * @param list<PanelVerdict> $votes
     */
    private function commentOf(ReviewRound $round, Decision $decision, array $votes): LoopReviewComment
    {
        $judged = $this->ledger->judgeDoneOf($round->id()->toRfc4122());
        $act = $this->findings->actListOf($round, $judged);
        $approvals = count(array_filter($votes, static fn (PanelVerdict $vote): bool => Decision::Approve === $vote->verdict->verdict));
        $summary = sprintf('%d of %d Code reviewers approve; findings to act on: %d.', $approvals, count($votes), count($act));

        return new LoopReviewComment($round->identity()->commits->head, $decision, $act, $summary, $this->openP2sOf($act, $judged->openP2s ?? new FindingIds()), $this->outcomesOf($round, $votes));
    }

    /**
     * @param list<PanelVerdict> $votes
     */
    private function anySeatAsksForChanges(array $votes): bool
    {
        return array_any($votes, static fn (PanelVerdict $vote): bool => Decision::Changes === $vote->verdict->verdict);
    }

    // Read from the act list the comment shows, because the judge step recorded the ids from the same merged list, so each open P2 is its entry with its own text.
    /**
     * @param list<Finding> $act
     *
     * @return list<Finding>
     */
    private function openP2sOf(array $act, FindingIds $ids): array
    {
        $wanted = [...$ids];

        return array_values(array_filter($act, static fn (Finding $entry): bool => Severity::P2 === $entry->severity && in_array($entry->id, $wanted, true)));
    }

    // Paired by position, because RoundDecision::votesOf() returns the votes in the round's reviewer order; the vote as the decision counted it, but the severity from the reviewer's own stored findings, because the act list may have merged or dropped the finding that sets it.
    /**
     * @param list<PanelVerdict> $votes
     *
     * @return list<OwnVerdict>
     */
    private function outcomesOf(ReviewRound $round, array $votes): array
    {
        return array_map(
            fn (RoundReviewer $reviewer, PanelVerdict $vote): OwnVerdict => new OwnVerdict($vote->lane, $vote->tier, $vote->verdict->verdict, $this->highestOf($this->verdicts->ofReviewer($reviewer)->findings ?? [])),
            $round->reviewers(),
            $votes,
        );
    }

    /**
     * @param list<Finding> $findings
     */
    private function highestOf(array $findings): ?Severity
    {
        return array_find(Severity::cases(), static fn (Severity $severity): bool => array_any($findings, static fn (Finding $finding): bool => $severity === $finding->severity));
    }
}
