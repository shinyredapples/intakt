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
use Intakt\Core\Watcher\Contract\WatchedHeads;
use Intakt\Plugin\Forge\Contract\HeadStatus;
use Symfony\Component\Uid\UuidV7;

// In review until the forge took the verdict, because until then the people on the pull request cannot see what to act on; after that the published verdict decides who acts next, because a publication alone asks the owner nothing (issue #4919).
final readonly class StoredLatestRoundStatus implements LatestRoundStatus
{
    public function __construct(
        private ReviewRounds $rounds,
        private VerdictForTheLoop $verdicts,
        private Ledger $ledger,
        private LedgerPayloads $payloads,
        private OwnerAsks $asks,
        // The watcher's state as well, because a newer head of an approved pull request is read by the watcher and goes red there without passing the lane.
        private WatchedHeads $watched,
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
            // Unreachable, because only the publication turns the loop's verdict into pending; the owner's if it ever came, as the pending head a publication posts waits for the owner.
            HeadStatus::Pending => ReviewStatus::WaitingOnYou,
        };
    }

    // Red CI first, because a head that failed goes back to its builder before the owner is asked to approve it.
    private function afterApproval(ReviewRound $round, DateTimeImmutable $publishedAt): ReviewStatus
    {
        $since = $this->startOf($round, $publishedAt);
        if ($this->sentBackSince($round, $since) || $this->watched->isRedSince($round->project(), $round->change(), $since)) {
            return ReviewStatus::WithBuilder;
        }

        // The loop's verdict says success, while the publication turned it into pending and recorded the ask, so only the recorded ask tells an approval that waits for the owner.
        return $this->asks->isAskedOn($round, $round->identity()->commits->head->hash) ? ReviewStatus::WaitingOnYou : ReviewStatus::Approved;
    }

    // From the round's start and not its publication, because a newer head can go red while the older approval is still being published; red CI from before the round belongs to a head the round already replaced. Cut to the whole second, because a database may keep the ledger's times only to the second while the id keeps milliseconds: red CI later in the opening second must still count.
    private function startOf(ReviewRound $round, DateTimeImmutable $publishedAt): DateTimeImmutable
    {
        $id = $round->id();

        return ($id instanceof UuidV7 ? $id->getDateTime() : $publishedAt)->setMicrosecond(0);
    }

    // The lane's send-back of any head of the change, because the lane only sends back a head that is newer than the review or that CI failed on since.
    private function sentBackSince(ReviewRound $round, DateTimeImmutable $since): bool
    {
        foreach ($this->ledger->readOfKindAbout(LedgerEventKind::RedCiSentBack, $round->project()) as $recorded) {
            $sentBack = $this->payloads->of($recorded, RedCiSentBack::class);
            if ($sentBack instanceof RedCiSentBack && $sentBack->isOf($round->change()) && $recorded->recordedAt >= $since) {
                return true;
            }
        }

        return false;
    }
}
