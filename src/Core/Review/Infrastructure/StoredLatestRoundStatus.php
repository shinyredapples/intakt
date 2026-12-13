<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use Intakt\Core\Review\Contract\LatestRoundStatus;
use Intakt\Core\Review\Contract\ReviewStatus;
use Intakt\Core\Review\Domain\OwnerFindings;
use Intakt\Core\Review\Domain\RoundState;
use Intakt\Core\Review\UseCase\PublishVerdict\VerdictForTheLoop;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewRounds;
use Intakt\Core\Watcher\Contract\ListedHeads;
use Intakt\Core\Watcher\Contract\WatchedHeads;
use Intakt\Plugin\Forge\Contract\AwaitedOwnerApproval;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\HeadStatus;
use Intakt\Plugin\Forge\Contract\ReviewToken;
use Symfony\Component\Uid\Uuid;

// From the status the forge took, because until then the people on the pull request cannot see the verdict, and after it an approval waits for CI or the merge while a request for changes waits for the builder, either of them waiting for the owner while only the owner settles some of its findings.
final readonly class StoredLatestRoundStatus implements LatestRoundStatus
{
    public function __construct(
        private ReviewRounds $rounds,
        private WatchedHeads $heads,
        private ListedHeads $listed,
        private VerdictForTheLoop $verdicts,
    ) {
    }

    public function of(string $project, string $change): ?ReviewStatus
    {
        $latest = $this->latestOf($project, $change);

        return null === $latest ? null : $this->statusOf($project, $change, $latest);
    }

    public function ofRound(string $project, string $change, string $round): ?ReviewStatus
    {
        $latest = $this->latestOf($project, $change);

        if (null === $latest || !Uuid::isValid($round) || !$latest['id']->equals(Uuid::fromString($round))) {
            return null;
        }

        return $this->statusOf($project, $change, $latest);
    }

    // Through the same status the label and the board read, so the watcher never asks for an approval the change no longer waits on.
    public function ownerApprovalAwaited(string $project, string $change): ?AwaitedOwnerApproval
    {
        $latest = $this->latestOf($project, $change);

        if (null === $latest || null === $latest['head'] || OwnerFindings::Open !== $latest['ownerFindings'] || ReviewStatus::WaitingOnYou !== $this->statusOf($project, $change, $latest)) {
            return null;
        }

        return new AwaitedOwnerApproval(new CommitId($latest['head']), new ReviewToken($latest['id']->toRfc4122()));
    }

    // A round published before migration Version20261213100000 is decided from its act list on each read until its next publication keeps the value, because the forge already shows its owner findings, and a backfill would move rows a rollback keeps.
    /**
     * @return array{id: Uuid, state: RoundState, published: ?HeadStatus, head: ?string, ownerFindings: OwnerFindings}|null
     */
    private function latestOf(string $project, string $change): ?array
    {
        $latest = $this->rounds->latestPublicationOf($project, $change);

        if (null === $latest) {
            return null;
        }

        $published = $latest['published'];
        $owner = $latest['ownerFindings'] ?? (in_array($published, [HeadStatus::Failure, HeadStatus::Success], true)
            ? $this->verdicts->ownerFindingsOfPublished($this->rounds->stored($latest['id']->toRfc4122()), $published)
            : OwnerFindings::None);

        return ['ownerFindings' => $owner] + $latest;
    }

    // A judged round without a status the forge took with its latest publication (not published yet, published before migration Version20261212110000, or published again by the release before after a rollback) is in review, so the judge's call places it on the board until its next publication keeps the status.
    /**
     * @param array{id: Uuid, state: RoundState, published: ?HeadStatus, head: ?string, ownerFindings: OwnerFindings} $latest
     */
    private function statusOf(string $project, string $change, array $latest): ReviewStatus
    {
        if (RoundState::Judged !== $latest['state']) {
            return ReviewStatus::InReview;
        }

        // Before the verdict, because red CI on the head is the builder's to fix whatever the reviewers said, and nobody else can act until it is green again.
        if ($this->heads->isRedSince($project, $change, $latest['id']->toRfc4122())) {
            return ReviewStatus::WithBuilder;
        }

        return match ($latest['published']) {
            HeadStatus::Success => $this->leavesOwnerFindingsOpen($project, $change, $latest) ? ReviewStatus::WaitingOnYou : ReviewStatus::Approved,
            HeadStatus::Failure => $this->leavesOwnerFindingsOpen($project, $change, $latest) ? ReviewStatus::WaitingOnYou : ReviewStatus::WithBuilder,
            // Waiting on you, because only an owner ask publishes pending: an approved protected head that needs the owner's approval (docs/architecture/handed-to-intakt.md).
            HeadStatus::Pending => ReviewStatus::WaitingOnYou,
            HeadStatus::Error, null => ReviewStatus::InReview,
        };
    }

    // Until the owner approves that head for this round or the pull request moves past it, because only the owner's approval of the head settles a finding only the owner can fix (#4872), and a head pushed over has no findings left to settle. The listing tells the move first, a CI line of the new head may come much later.
    /**
     * @param array{id: Uuid, state: RoundState, published: ?HeadStatus, head: ?string, ownerFindings: OwnerFindings} $latest
     */
    private function leavesOwnerFindingsOpen(string $project, string $change, array $latest): bool
    {
        $head = $latest['head'];
        if (OwnerFindings::Open !== $latest['ownerFindings'] || null === $head) {
            return false;
        }

        $listed = $this->listed->headOf($project, $change);
        $awaited = new AwaitedOwnerApproval(new CommitId($head), new ReviewToken($latest['id']->toRfc4122()));

        // The listing decides the move alone while it holds a head, because it is newer than any CI line.
        return null === $listed
            ? $this->heads->ownerFindingsOpenAt($project, $change, $awaited)
            : 0 === strcasecmp($listed, $head) && !$this->heads->ownerApproved($project, $change, $awaited);
    }
}
