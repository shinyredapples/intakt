<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use Intakt\Core\Build\Contract\ParkedQuestions;
use Intakt\Core\Build\Contract\QuestionedHead;
use Intakt\Core\Review\Contract\LatestRoundStatus;
use Intakt\Core\Review\Contract\ReviewStatus;
use Intakt\Core\Review\Domain\OwnerFindings;
use Intakt\Core\Review\Domain\RoundState;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewRounds;
use Intakt\Core\Watcher\Contract\ListedHead;
use Intakt\Core\Watcher\Contract\ListedHeads;
use Intakt\Core\Watcher\Contract\ProtectedAsk;
use Intakt\Core\Watcher\Contract\ProtectedAskState;
use Intakt\Core\Watcher\Contract\WatchedHeads;
use Intakt\Plugin\Forge\Contract\HeadStatus;
use Symfony\Component\Uid\Uuid;

// From the status the forge took, because until then the people on the pull request cannot see the verdict, and after it an approval waits for CI or the merge while a request for changes waits for the builder.
final readonly class StoredLatestRoundStatus implements LatestRoundStatus
{
    public function __construct(
        private ReviewRounds $rounds,
        private WatchedHeads $heads,
        private ListedHeads $listed,
        private ParkedQuestions $questions,
    ) {
    }

    public function of(string $project, string $change): ?ReviewStatus
    {
        $latest = $this->rounds->latestPublicationOf($project, $change);

        return null === $latest ? null : $this->statusOf($project, $change, $latest);
    }

    public function ofRound(string $project, string $change, string $round): ?ReviewStatus
    {
        $latest = $this->rounds->latestPublicationOf($project, $change);

        if (null === $latest || !Uuid::isValid($round) || !$latest['id']->equals(Uuid::fromString($round))) {
            return null;
        }

        return $this->statusOf($project, $change, $latest);
    }

    // A judged round without a status the forge took with its latest publication (not published yet, published before migration Version20261212110000, or published again by the release before after a rollback) is in review, so the judge's call places it on the board until its next publication keeps the status.
    /**
     * @param array{id: Uuid, state: RoundState, published: ?HeadStatus, ownerFindings: ?OwnerFindings, ownerFindingsLeftOpen: bool} $latest
     */
    private function statusOf(string $project, string $change, array $latest): ReviewStatus
    {
        // Before every other wait and before the round's own state, because the rework run sent to fix the listed head asked the owner instead, so nobody else can act on that head until the answer, not even a re-review queued on it; read again on each pass, so the status moves on at the same head once the question is gone.
        if ($this->heldUpByAQuestion($project, $change)) {
            return ReviewStatus::WaitingOnYou;
        }

        if (RoundState::Judged !== $latest['state']) {
            return ReviewStatus::InReview;
        }

        // Whatever status the forge took and whichever round is the latest, because a split approval publishes success beside an owner-only finding, a request for changes beside one still needs the owner's word before the head can merge (#4872), and a head listed again brings its open findings back over the round and the red CI of the head listed between. The listing and the ledger are read only for a change one of whose publications left owner findings open, so every other card costs no read more.
        $waiting = $latest['ownerFindingsLeftOpen'] ? $this->ownerWait($project, $change) : null;

        if (null !== $waiting) {
            return $this->heads->isListedHeadRedSince($waiting['listed'], $waiting['round']) ? ReviewStatus::WithBuilder : ReviewStatus::WaitingOnYou;
        }

        // Before the verdict, because red CI on the head is the builder's to fix whatever the reviewers said, and nobody else can act until it is green again.
        if ($this->heads->isRedSince($project, $change, $latest['id']->toRfc4122())) {
            return ReviewStatus::WithBuilder;
        }

        return match ($latest['published']) {
            HeadStatus::Success => ReviewStatus::Approved,
            HeadStatus::Failure => ReviewStatus::WithBuilder,
            HeadStatus::Pending => $this->protectedStatusOf($project, $change),
            HeadStatus::Error, null => ReviewStatus::InReview,
        };
    }

    // At the head of the newest listing, read only when a question holds up some head of the pull request, so every other card costs no read of the listing, and a replacement head ends the wait as soon as it is listed.
    private function heldUpByAQuestion(string $project, string $change): bool
    {
        $questioned = $this->questions->headsHeldUpOn($project, $change);

        if ([] === $questioned) {
            return false;
        }

        $head = $this->listed->headOf($project, $change);

        return array_any($questioned, static fn (QuestionedHead $questionedHead): bool => $questionedHead->head === $head);
    }

    // At the head of the newest listing, not the newest CI line, because a replacement head ends the wait before CI says anything of it, and a head listed again brings its open findings back even after a pending line of the head between.
    /**
     * @return array{round: string, listed: ListedHead}|null
     */
    private function ownerWait(string $project, string $change): ?array
    {
        $head = $this->listed->headOf($project, $change);
        $round = null === $head ? null : $this->heads->ownerFindingsOpenAt($project, $change, $head);

        return null === $head || null === $round ? null : ['round' => $round, 'listed' => new ListedHead($project, $change, $head)];
    }

    // Pending alone proves neither an ask nor an approval, so the ledger's ask for the listed head decides: waiting on the owner until the owner's approval of that head is recorded, then approved like any approval; no ask for the listed head (a replacement head, an ask the ledger never took) leaves the head in review (docs/architecture/handed-to-intakt.md).
    private function protectedStatusOf(string $project, string $change): ReviewStatus
    {
        $head = $this->listed->headOf($project, $change);
        $ask = null === $head ? null : $this->heads->protectedAskAt($project, $change, $head);

        if (!$ask instanceof ProtectedAsk) {
            return ReviewStatus::InReview;
        }

        return ProtectedAskState::Approved === $ask->state ? ReviewStatus::Approved : ReviewStatus::WaitingOnYou;
    }
}
