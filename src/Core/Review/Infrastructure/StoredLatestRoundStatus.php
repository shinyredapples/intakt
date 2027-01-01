<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use DateTimeImmutable;
use Intakt\Core\Build\Contract\ParkedQuestions;
use Intakt\Core\Build\Contract\PullRequestHead;
use Intakt\Core\Ledger\Contract\RecordedEvents;
use Intakt\Core\Merge\Contract\LandingBoards;
use Intakt\Core\Review\Contract\ChangeAddress;
use Intakt\Core\Review\Contract\LatestRoundStatus;
use Intakt\Core\Review\Contract\ReviewStatus;
use Intakt\Core\Review\Domain\OwnerFindings;
use Intakt\Core\Review\Domain\RoundState;
use Intakt\Core\Review\UseCase\DecideRound\UnjudgedRounds;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewRounds;
use Intakt\Core\Watcher\Contract\ListedHead;
use Intakt\Core\Watcher\Contract\ListedHeads;
use Intakt\Core\Watcher\Contract\ProtectedAskState;
use Intakt\Core\Watcher\Contract\WatchedHeads;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\HeadStatus;
use Intakt\Plugin\Forge\Contract\OwnerDecisionKind;
use Symfony\Component\Uid\Uuid;

// From the status the forge took, because until then the people on the pull request cannot see the verdict, and after it an approval waits for CI or the merge while a request for changes waits for the builder.
final readonly class StoredLatestRoundStatus implements LatestRoundStatus
{
    /** @param ?array<string, array<string, array{id: Uuid, state: RoundState, published: ?HeadStatus, ownerFindings: ?OwnerFindings, ownerFindingsLeftOpen: bool}>> $publications */
    public function __construct(
        private ReviewRounds $rounds,
        private WatchedHeads $heads,
        private ListedHeads $listed,
        private ParkedQuestions $questions,
        private LandingBoards $landing,
        private UnjudgedRounds $unjudged,
        private ?array $publications = null,
    ) {
    }

    public function forBoard(RecordedEvents $events): self
    {
        return clone($this, ['heads' => $this->heads->withCiHistory($events), 'publications' => $this->rounds->latestPublications()]);
    }

    public function of(string $project, string $change): ?ReviewStatus
    {
        $latest = $this->publicationOf($project, $change);

        return null === $latest ? null : $this->statusOf($project, $change, $latest);
    }

    public function ofRound(string $project, string $change, string $round): ?ReviewStatus
    {
        $latest = $this->publicationOf($project, $change);

        if (null === $latest || !Uuid::isValid($round) || !$latest['id']->equals(Uuid::fromString($round))) {
            return null;
        }

        return $this->statusOf($project, $change, $latest);
    }

    /**
     * @return array{id: Uuid, state: RoundState, published: ?HeadStatus, ownerFindings: ?OwnerFindings, ownerFindingsLeftOpen: bool}|null
     */
    private function publicationOf(string $project, string $change): ?array
    {
        return null === $this->publications
            ? $this->rounds->latestPublicationOf($project, $change)
            : ($this->publications[$project][ChangeAddress::canonical($change)] ?? null);
    }

    // A parked question to the owner on the listed head waits on the owner whatever the round's state. A judged round without a status the forge took with its latest publication (not published yet, published before migration Version20261212110000, or published again by the release before after a rollback) is in review, so the judge's call places it on the board until its next publication keeps the status.
    /**
     * @param array{id: Uuid, state: RoundState, published: ?HeadStatus, ownerFindings: ?OwnerFindings, ownerFindingsLeftOpen: bool} $latest
     */
    private function statusOf(string $project, string $change, array $latest): ReviewStatus
    {
        // Before any round state, because the builder of the head stopped to ask the owner, so nobody else acts on that head until the question is gone, also before the first judged round.
        if ($this->questionWaitsAtTheListedHead($project, $change)) {
            return ReviewStatus::WaitingOnYou;
        }

        $deciding = RoundState::Judged === $latest['state'] ? $latest : $this->askedRoundBehindEndedOnes($project, $change);

        return null === $deciding ? ReviewStatus::InReview : $this->statusOfJudged($project, $change, $deciding);
    }

    // From Intakt's own record of the parked question, never a label or the question's text, and only at the head of the newest listing, because a replacement head ends the wait before CI says anything of it. The parked heads of the project come in one read and the listing is read only when a question names the pull request.
    private function questionWaitsAtTheListedHead(string $project, string $change): bool
    {
        $asked = array_filter($this->questions->headsOf($project), static fn (PullRequestHead $head): bool => ChangeAddress::sameChange($head->change->value, $change));

        if ([] === $asked) {
            return false;
        }

        $listed = $this->listedHeadOf($project, $change);

        return null !== $listed && array_any($asked, static fn (PullRequestHead $head): bool => $head->head->hash === $listed);
    }

    // The approved head while its landing turn's merge of main is listed, because otherwise the status would fall back in the middle of the landing, and the label written for it would pass for a person's edit and stop the landing (docs/architecture/merge.md).
    private function listedHeadOf(string $project, string $change): ?string
    {
        $listed = $this->listed->headOf($project, $change);

        return null === $listed ? null : $this->landing->of($project)->reviewedHeadOf(new ChangeId($change), new CommitId($listed))->hash;
    }

    // The round whose approval waits for the owner or was answered, because a later round that ended unjudged will never say anything of the head, while one that can still be judged may. Null for a head neither asked about nor answered, which stays in review.
    /**
     * @return array{id: Uuid, state: RoundState, published: ?HeadStatus, ownerFindings: ?OwnerFindings, ownerFindingsLeftOpen: bool}|null
     */
    private function askedRoundBehindEndedOnes(string $project, string $change): ?array
    {
        $head = $this->listedHeadOf($project, $change);
        $judged = null === $head ? null : $this->rounds->judgedPublicationAt($project, $change, new CommitId($head));

        if (null === $head || null === $judged || HeadStatus::Pending !== $judged['published'] || !$this->ownerStateOn($project, $change, $head) instanceof ProtectedAskState) {
            return null;
        }

        // Not behind a published one, because only a withdrawal publishes an unjudged round, and the pull request then shows that failure instead of the wait.
        return array_all($judged['unjudgedAfter'], fn (array $later): bool => !$later['publishedAt'] instanceof DateTimeImmutable && $this->unjudged->endedUnjudged($later['id'], $later['state'])) ? $judged : null;
    }

    /**
     * @param array{id: Uuid, state: RoundState, published: ?HeadStatus, ownerFindings: ?OwnerFindings, ownerFindingsLeftOpen: bool} $latest
     */
    private function statusOfJudged(string $project, string $change, array $latest): ReviewStatus
    {
        // Whatever status the forge took and whichever round is the latest, because a split approval publishes success beside an owner-only finding, a request for changes beside one still needs the owner's word before the head can merge (#4872), and a head listed again brings its open findings back over the round and the red CI of the head listed between. The listing and the ledger are read only for a change one of whose publications left owner findings open, so ownerWait() adds no listing read for a card without open owner findings.
        $waiting = $latest['ownerFindingsLeftOpen'] ? $this->ownerWait($project, $change) : null;

        if (null !== $waiting) {
            return $this->statusWithOwnerFindingsOpen($waiting['listed'], $waiting['round']);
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

    // At the head of the newest listing, not the newest CI line, because a replacement head ends the wait before CI says anything of it, and a head listed again brings its open findings back even after a pending line of the head between.
    /**
     * @return array{round: string, listed: ListedHead}|null
     */
    private function ownerWait(string $project, string $change): ?array
    {
        $head = $this->listedHeadOf($project, $change);
        $round = null === $head ? null : $this->heads->ownerFindingsOpenAt($project, $change, $head);

        return null === $head || null === $round ? null : ['round' => $round, 'listed' => new ListedHead($project, $change, $head)];
    }

    // A send-back leaves the findings open but ends the wait on the owner, because the owner has answered for this head.
    private function statusWithOwnerFindingsOpen(ListedHead $listed, string $round): ReviewStatus
    {
        $sentBack = OwnerDecisionKind::Changes === $this->heads->ownerDecisionOn($listed)?->kind;

        return $sentBack || $this->heads->isListedHeadRedSince($listed, $round) ? ReviewStatus::WithBuilder : ReviewStatus::WaitingOnYou;
    }

    // Pending alone proves neither an ask nor an approval, so the ledger's lines decide: waiting on the owner from the ask until the owner approved the listed head, or the same decision on another head, then approved like any approval, or with the builder once the owner sent the listed head back; neither an ask nor a decision (a head not ready for the owner yet, a replacement head, an ask the ledger never took) leaves the head in review (docs/architecture/handed-to-intakt.md).
    private function protectedStatusOf(string $project, string $change): ReviewStatus
    {
        $head = $this->listedHeadOf($project, $change);

        return match (null === $head ? null : $this->ownerStateOn($project, $change, $head)) {
            ProtectedAskState::Approved => ReviewStatus::Approved,
            ProtectedAskState::SentBack => ReviewStatus::WithBuilder,
            ProtectedAskState::Open => ReviewStatus::WaitingOnYou,
            null => ReviewStatus::InReview,
        };
    }

    // A request proves that a reviewer judged this head, the whole round for one at the end and at least one reviewer for one a verdict raised, and either waits for the owner; a question about a decision it shows, or a decision without an ask, counts only once a review of this head was published, because both may cover a replacement head while only the head before it has a review.
    private function ownerStateOn(string $project, string $change, string $head): ?ProtectedAskState
    {
        $state = $this->heads->protectedAskStateAt($project, $change, $head);
        $isReviewed = $state instanceof ProtectedAskState && (true === $this->heads->protectedAskAt($project, $change, $head)?->isRequest() || HeadStatus::Pending === $this->rounds->verdictAt($project, $change, new CommitId($head))->status);

        return $isReviewed ? $state : null;
    }
}
