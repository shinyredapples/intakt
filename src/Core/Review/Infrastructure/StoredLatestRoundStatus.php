<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use DateTimeImmutable;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\LedgerPayloads;
use Intakt\Core\Review\Contract\LatestRoundStatus;
use Intakt\Core\Review\Contract\RedCiSentBack;
use Intakt\Core\Review\Contract\ReviewStatus;
use Intakt\Core\Review\Domain\ReviewRound;
use Intakt\Core\Review\Domain\RoundState;
use Intakt\Core\Review\UseCase\PublishVerdict\OwnerAsks;
use Intakt\Core\Review\UseCase\PublishVerdict\VerdictForTheLoop;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewRounds;
use Intakt\Plugin\Forge\Contract\HeadStatus;

// In review until the forge took the verdict, because until then the people on the pull request cannot see what to act on; after that the published verdict decides who acts next, because a publication alone asks the owner nothing (issue #4919).
final readonly class StoredLatestRoundStatus implements LatestRoundStatus
{
    public function __construct(
        private ReviewRounds $rounds,
        private VerdictForTheLoop $verdicts,
        private Ledger $ledger,
        private LedgerPayloads $payloads,
        private OwnerAsks $asks,
    ) {
    }

    public function of(string $project, string $change): ?ReviewStatus
    {
        $latest = array_first($this->rounds->ofEverySpelling($project, $change));

        if (!$latest instanceof ReviewRound) {
            return null;
        }

        $publishedAt = $latest->publishedAt();
        if (RoundState::Judged !== $latest->state() || !$publishedAt instanceof DateTimeImmutable) {
            return ReviewStatus::InReview;
        }

        return $this->afterPublication($latest, $publishedAt);
    }

    // From the verdict the loop was given, so the status never tells another outcome than the pull request shows.
    private function afterPublication(ReviewRound $round, DateTimeImmutable $publishedAt): ReviewStatus
    {
        return match ($this->verdicts->of($round)->status) {
            HeadStatus::Success => $this->afterApproval($round, $publishedAt),
            HeadStatus::Failure => ReviewStatus::WithBuilder,
            // Intakt could not review the head, so the next move is still its own.
            HeadStatus::Error => ReviewStatus::InReview,
            // The owner's, because a pending head waits for a person's approval (docs/architecture/handed-to-intakt.md).
            HeadStatus::Pending => ReviewStatus::WaitingOnYou,
        };
    }

    // Red CI first, because a head that failed goes back to its builder before the owner is asked to approve it.
    private function afterApproval(ReviewRound $round, DateTimeImmutable $publishedAt): ReviewStatus
    {
        if ($this->wentRedSince($round, $publishedAt)) {
            return ReviewStatus::WithBuilder;
        }

        // The loop's verdict says success, while the publication turned it into pending and recorded the ask, so only the recorded ask tells an approval that waits for the owner.
        return $this->asks->isAskedOn($round, $round->identity()->commits->head->hash) ? ReviewStatus::WaitingOnYou : ReviewStatus::Approved;
    }

    // Any head of the change sent back for red CI at or after the publication, because the lane only sends back a head that is newer than the review or that CI failed on since.
    private function wentRedSince(ReviewRound $round, DateTimeImmutable $publishedAt): bool
    {
        foreach ($this->ledger->readOfKindAbout(LedgerEventKind::RedCiSentBack, $round->project()) as $recorded) {
            $sentBack = $this->payloads->of($recorded, RedCiSentBack::class);
            if ($sentBack instanceof RedCiSentBack && $sentBack->isOf($round->change()) && $recorded->recordedAt >= $publishedAt) {
                return true;
            }
        }

        return false;
    }
}
