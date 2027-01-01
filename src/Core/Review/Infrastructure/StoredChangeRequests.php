<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use DateTimeImmutable;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\LedgerPayloads;
use Intakt\Core\Merge\Contract\LandingBoards;
use Intakt\Core\Merge\Contract\LandingHead;
use Intakt\Core\Review\Contract\BudgetOutcome;
use Intakt\Core\Review\Contract\ChangeAddress;
use Intakt\Core\Review\Contract\ChangeRequests;
use Intakt\Core\Review\Contract\RedCiSentBack;
use Intakt\Core\Review\Contract\VerdictStepDone;
use Intakt\Core\Review\Domain\BuilderFeedback;
use Intakt\Core\Review\Domain\CycleTally;
use Intakt\Core\Review\Domain\ReviewRound;
use Intakt\Core\Review\Domain\RoundState;
use Intakt\Core\Review\UseCase\HandBudgetHeadToLanding\BudgetHandOffs;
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
        private LandingBoards $landing,
        private BudgetHandOffs $handOffs,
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
        if (!$this->asksForChanges($round)) {
            return false;
        }

        $judged = $this->judgeSteps->judgeDoneOf($round->id()->toRfc4122());

        // Not when every entry is the owner's, because that request waits on the owner as a Needs-you card and the builder cannot settle it on its branch.
        if ($this->waitsOnlyOnTheOwner($round, $judged)) {
            return false;
        }

        // Asked of the queue as it is now and not only of the recorded hand-off, because a refused head leaves the queue and must go back to the builder. The queue last, because a hand-off settled between the two reads is then seen in it.
        return BudgetOutcome::Merge !== $judged?->budget || (!$this->handOffs->isAwaited($round) && !$this->isInLanding($project, $change, $head));
    }

    public function completedCycles(string $project, string $change): int
    {
        return CycleTally::of($this->publishedRequests($project, $change), $this->redCiSendBacksOf($project, $change));
    }

    // By the round that gave each decision, because a clean merge of main keeps it and sends nothing back a second time, while only the merged head's round may have been published.
    public function publishedRequests(string $project, string $change): int
    {
        $published = array_filter(
            $this->rounds->ofEverySpelling($project, $change),
            fn (ReviewRound $round): bool => RoundState::Judged === $round->state() && $round->publishedAt() instanceof DateTimeImmutable && $this->asksForChanges($round),
        );

        return count(array_unique(array_map(fn (ReviewRound $round): string => $this->decidedBy($round->id()->toRfc4122()), $published)));
    }

    // Through every merge in a row, because a kept decision names only the round right before it.
    private function decidedBy(string $round): string
    {
        while (null !== $kept = $this->judgeSteps->judgeDoneOf($round)?->keptFrom) {
            $round = $kept;
        }

        return $round;
    }

    private function asksForChanges(ReviewRound $round): bool
    {
        $verdict = $this->verdicts->of($round);

        return HeadStatus::Failure === $verdict->status && null !== $verdict->comment;
    }

    private function waitsOnlyOnTheOwner(ReviewRound $round, ?VerdictStepDone $judged): bool
    {
        return new BuilderFeedback()->waitsOnlyOnTheOwner($this->findings->actListOf($round, $judged));
    }

    private function isInLanding(string $project, string $change, CommitId $head): bool
    {
        $board = $this->landing->of($project);
        $inLanding = $board->holder instanceof LandingHead ? [$board->holder, ...$board->waiting] : $board->waiting;

        return array_any($inLanding, static fn (LandingHead $landing): bool => ChangeAddress::sameChange($landing->change->value, $change) && $landing->head->equals($head));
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
