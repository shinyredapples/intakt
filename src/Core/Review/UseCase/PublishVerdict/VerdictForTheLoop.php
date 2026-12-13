<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\PublishVerdict;

use Intakt\Core\Review\Contract\ChangeDecision;
use Intakt\Core\Review\Contract\Decision;
use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\FindingIds;
use Intakt\Core\Review\Contract\FixableBy;
use Intakt\Core\Review\Contract\PanelVerdict;
use Intakt\Core\Review\Contract\ReplayMark;
use Intakt\Core\Review\Contract\Severity;
use Intakt\Core\Review\Domain\OwnerFindings;
use Intakt\Core\Review\Domain\ReviewRound;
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
    private RoundDecision $decision;

    public function __construct(
        StoredVerdicts $verdicts,
        private StoredFindings $findings,
        private RoundLedgerReading $ledger,
        ChangeDecision $decision,
    ) {
        $this->decision = new RoundDecision($verdicts, $ledger, $decision);
    }

    public function of(ReviewRound $round): PublishedVerdict
    {
        // Before any vote is read, because a replay plays a recorded review back, so its votes were never given on this head and must never reach the forge as a verdict; before the stale mark too, because a replay was never published as a review, so it has nothing to withdraw.
        if (ReplayMark::Replay === $round->replayMark()) {
            return new PublishedVerdict($round->identity()->commits->head, HeadStatus::Error, 'Intakt does not count a replay as a review of this head.', null, $this->tokenOf($round));
        }

        // Before any vote is read, because the head was refused after the round started (it no longer boots), so an approval queued earlier must never reach the forge as a success.
        if ($round->hasStaleVerdicts()) {
            return new PublishedVerdict($round->identity()->commits->head, HeadStatus::Failure, 'Intakt withdrew its review: this head does not boot.', null, $this->tokenOf($round));
        }

        return $this->reviewed($round);
    }

    // Only a verdict with its comment, because only that one holds an act list the owner can be asked to settle (a withdrawal carries no comment): a request for changes by its P1 and P2, a split approval by the P2s it leaves open. A P3 never, because it blocks nothing and an owner's P3 is a proposal the builder never acts on.
    public function ownerFindingsOf(ReviewRound $round, PublishedVerdict $published): OwnerFindings
    {
        if (null === $published->comment || !in_array($published->status, [HeadStatus::Failure, HeadStatus::Success], true)) {
            return OwnerFindings::None;
        }

        $judged = $this->ledger->judgeDoneOf($round->id()->toRfc4122());
        $act = $this->findings->actListOf($round, $judged);
        $blocking = HeadStatus::Success === $published->status
            ? $this->openP2sOf($act, $judged->openP2s ?? new FindingIds())
            : array_filter($act, static fn (Finding $entry): bool => Severity::P3 !== $entry->severity);

        return array_any($blocking, static fn (Finding $entry): bool => FixableBy::Owner === $entry->fixable_by) ? OwnerFindings::Open : OwnerFindings::None;
    }

    // Decided again only while the verdict still carries the status the forge took, because a round whose votes or act list changed since must not wait on the owner for findings the forge never showed. A stale mark is left out, because until the withdrawal is published the forge still shows the verdict it took, as a round whose owner findings are kept waits until its next publication.
    public function ownerFindingsOfPublished(ReviewRound $round, HeadStatus $published): OwnerFindings
    {
        $verdict = ReplayMark::Replay === $round->replayMark() ? $this->of($round) : $this->reviewed($round);

        return $published === $verdict->status ? $this->ownerFindingsOf($round, $verdict) : OwnerFindings::None;
    }

    // The status alone, because a comment that would leak a secret must not reach the forge in any form.
    public function unpublishable(ReviewRound $round): PublishedVerdict
    {
        return new PublishedVerdict($round->identity()->commits->head, HeadStatus::Error, 'Intakt could not publish its review of this head.', null, $this->tokenOf($round));
    }

    // The round's id, so a retried publication finds the comment an earlier attempt posted.
    private function tokenOf(ReviewRound $round): ReviewToken
    {
        return new ReviewToken($round->id()->toRfc4122());
    }

    // A stale mark left out, because until the withdrawal reaches the forge it still shows the verdict the votes gave.
    private function reviewed(ReviewRound $round): PublishedVerdict
    {
        // Not reviewed, because only a judging that failed for good publishes a round before its judge transition, so the round has no act list.
        if (RoundState::Judged !== $round->state()) {
            return $this->unreviewed($round);
        }

        $votes = $this->decision->votesOf($round);
        $decision = $this->decision->of($round, $votes);
        if (Decision::Blocked === $decision) {
            return $this->unreviewed($round);
        }

        $head = $round->identity()->commits->head;
        $comment = $this->commentOf($round, $decision, $votes);

        // From the comment's verdict, not the decision, so the status and the comment never tell the loop two outcomes.
        return Decision::Approve === $comment->verdict()
            ? new PublishedVerdict($head, HeadStatus::Success, 'Intakt approves this head.', $comment->text(), $this->tokenOf($round), new CommentBodies(), $comment->openP2Section())
            : new PublishedVerdict($head, HeadStatus::Failure, 'Intakt asks for changes on this head.', $comment->text(), $this->tokenOf($round));
    }

    private function unreviewed(ReviewRound $round): PublishedVerdict
    {
        return new PublishedVerdict($round->identity()->commits->head, HeadStatus::Error, 'Intakt could not review this head.', null, $this->tokenOf($round));
    }

    /**
     * @param list<PanelVerdict> $votes
     */
    private function commentOf(ReviewRound $round, Decision $decision, array $votes): LoopReviewComment
    {
        $judged = $this->ledger->judgeDoneOf($round->id()->toRfc4122());
        $act = $this->findings->actListOf($round, $judged);
        $approvals = count(array_filter($votes, static fn (PanelVerdict $vote): bool => Decision::Approve === $vote->verdict->verdict));
        $summary = sprintf('%d of %d reviewers approve; findings to act on: %d.', $approvals, count($votes), count($act));

        return new LoopReviewComment($round->identity()->commits->head, $decision, $act, $summary, $this->openP2sOf($act, $judged->openP2s ?? new FindingIds()));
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
}
