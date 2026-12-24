<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use DateTimeImmutable;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\LedgerPayloads;
use Intakt\Core\Review\Contract\ChangeRequests;
use Intakt\Core\Review\Contract\RedCiSentBack;
use Intakt\Core\Review\Domain\BuilderFeedback;
use Intakt\Core\Review\Domain\CycleTally;
use Intakt\Core\Review\Domain\ReviewRound;
use Intakt\Core\Review\Domain\RoundState;
use Intakt\Core\Review\UseCase\PublishVerdict\VerdictForTheLoop;
use Intakt\Core\Review\UseCase\ReviewChange\RoundLedgerReading;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewRounds;
use Intakt\Core\Review\UseCase\RunReviewRound\StoredFindings;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\HeadStatus;

final readonly class StoredChangeRequests implements ChangeRequests
{
    public function __construct(
        private ReviewRounds $rounds,
        private VerdictForTheLoop $verdicts,
        private Ledger $ledger,
        private LedgerPayloads $payloads,
        private StoredFindings $findings,
        private RoundLedgerReading $judgeSteps,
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

        // With a comment only, because the loop also publishes a failure without one when it withdraws its review of a head that no longer boots, which asks for no change. Not when every entry is the owner's, because that request waits on the owner as a Needs-you card and the builder cannot settle it on its branch.
        return $this->asksForChanges($round) && !$this->waitsOnlyOnTheOwner($round);
    }

    public function completedCycles(string $project, string $change): int
    {
        return CycleTally::of($this->publishedRequests($project, $change), $this->redCiSendBacksOf($project, $change));
    }

    public function publishedRequests(string $project, string $change): int
    {
        return count(array_filter(
            $this->rounds->ofEverySpelling($project, $change),
            fn (ReviewRound $round): bool => RoundState::Judged === $round->state() && $round->publishedAt() instanceof DateTimeImmutable && $this->asksForChanges($round),
        ));
    }

    private function asksForChanges(ReviewRound $round): bool
    {
        $verdict = $this->verdicts->of($round);

        return HeadStatus::Failure === $verdict->status && null !== $verdict->comment;
    }

    private function waitsOnlyOnTheOwner(ReviewRound $round): bool
    {
        return new BuilderFeedback()->waitsOnlyOnTheOwner($this->findings->actListOf($round, $this->judgeSteps->judgeDoneOf($round->id()->toRfc4122())));
    }

    // Without those of heads behind main, because what failed there may be main's, and the rework merges main first.
    /**
     * @return list<int>
     */
    private function redCiSendBacksOf(string $project, string $change): array
    {
        $sentBack = [];
        foreach ($this->ledger->readOfKindAbout(LedgerEventKind::RedCiSentBack, $project) as $recorded) {
            $payload = $this->payloads->of($recorded, RedCiSentBack::class);
            if ($payload instanceof RedCiSentBack && $payload->containedMain && $payload->isOf($change)) {
                $sentBack[] = $payload->requestsBefore;
            }
        }

        return $sentBack;
    }
}
