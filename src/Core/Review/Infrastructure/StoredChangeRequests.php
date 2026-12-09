<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use DateTimeImmutable;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Review\Contract\ChangeAddress;
use Intakt\Core\Review\Contract\ChangeRequests;
use Intakt\Core\Review\Domain\CycleTally;
use Intakt\Core\Review\Domain\ReviewRound;
use Intakt\Core\Review\Domain\RoundState;
use Intakt\Core\Review\UseCase\PublishVerdict\VerdictForTheLoop;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewRounds;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\HeadStatus;

final readonly class StoredChangeRequests implements ChangeRequests
{
    public function __construct(
        private ReviewRounds $rounds,
        private VerdictForTheLoop $verdicts,
        private Ledger $ledger,
    ) {
    }

    public function areAskedOn(string $project, string $change, CommitId $head): bool
    {
        // The newest published round of the head, not its newest judged one, because a verdict still queued may never reach the pull request (a publication that refuses its text publishes an error status instead and records no publication), and until it does the pull request still shows the round published before it.
        $round = array_find(
            $this->rounds->ofEverySpelling($project, $change),
            static fn (ReviewRound $round): bool => RoundState::Judged === $round->state() && $round->publishedAt() instanceof DateTimeImmutable && $round->identity()->commits->head->hash === $head->hash,
        );

        if (!$round instanceof ReviewRound) {
            return false;
        }

        // With a comment only, because the loop also publishes a failure without one when it withdraws its review of a head that no longer boots, which asks for no change.
        return $this->asksForChanges($round);
    }

    public function completedCycles(string $project, string $change): int
    {
        return CycleTally::of($this->changeRequestsOf($project, $change), $this->redCiSendBacksOf($project, $change));
    }

    /**
     * @return list<DateTimeImmutable>
     */
    private function changeRequestsOf(string $project, string $change): array
    {
        $published = [];
        foreach ($this->rounds->ofEverySpelling($project, $change) as $round) {
            $at = $round->publishedAt();
            if (RoundState::Judged === $round->state() && $at instanceof DateTimeImmutable && $this->asksForChanges($round)) {
                $published[] = $at;
            }
        }

        return $published;
    }

    private function asksForChanges(ReviewRound $round): bool
    {
        $verdict = $this->verdicts->of($round);

        return HeadStatus::Failure === $verdict->status && null !== $verdict->comment;
    }

    // Matched by the canonical change, like the rounds, so every head the change pushed counts in one row.
    /**
     * @return list<DateTimeImmutable>
     */
    private function redCiSendBacksOf(string $project, string $change): array
    {
        $sentBack = [];
        foreach ($this->ledger->readOfKindAbout(LedgerEventKind::RedCiSentBack, $project) as $recorded) {
            if ($this->isOfChange($recorded, $change)) {
                $sentBack[] = $recorded->recordedAt;
            }
        }

        return $sentBack;
    }

    private function isOfChange(RecordedEvent $recorded, string $change): bool
    {
        $payload = json_decode($recorded->event->payload, true);

        return is_array($payload) && is_string($payload['change'] ?? null) && ChangeAddress::sameChange($payload['change'], $change);
    }
}
