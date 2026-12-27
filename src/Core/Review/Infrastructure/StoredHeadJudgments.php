<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use DateTimeImmutable;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\LedgerPayloads;
use Intakt\Core\Ledger\Contract\Mentions;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Review\Contract\BudgetOutcome;
use Intakt\Core\Review\Contract\HeadJudgments;
use Intakt\Core\Review\Contract\ReviewTermMalformed;
use Intakt\Core\Review\Contract\VerdictStepDone;
use Intakt\Core\Review\Domain\ReviewRound;
use Intakt\Core\Review\Domain\RoundState;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewRounds;
use Intakt\Plugin\Forge\Contract\CommitIdMalformed;
use Override;

// By the order of the rounds and not of the publications, because a verdict still queued for the pull request already decides (docs/architecture/review-flow.md#the-round-budget).
final readonly class StoredHeadJudgments implements HeadJudgments
{
    public function __construct(
        private ReviewRounds $rounds,
        private Ledger $ledger,
        private LedgerPayloads $payloads,
    ) {
    }

    #[Override]
    public function mergeWithdrawnAt(string $project, string $change, string $head): ?DateTimeImmutable
    {
        $judgings = $this->judgingsOf($this->judgedRoundsAt($project, $change, $head));
        $newest = array_first($judgings);

        return $newest instanceof RecordedEvent && $this->withdraws($newest, array_slice($judgings, 1)) ? $newest->recordedAt : null;
    }

    /**
     * @return list<string>
     */
    private function judgedRoundsAt(string $project, string $change, string $head): array
    {
        $judged = array_filter($this->rounds->ofEverySpelling($project, $change), static fn (ReviewRound $round): bool => RoundState::Judged === $round->state() && $head === self::readableHeadOf($round));

        return array_map(static fn (ReviewRound $round): string => $round->id()->toRfc4122(), array_values($judged));
    }

    // Null also for a damaged identity, because a throw here would keep every head of the change from landing, and such a round cannot show that it judged this commit.
    private static function readableHeadOf(ReviewRound $round): ?string
    {
        try {
            return $round->headHash();
        } catch (CommitIdMalformed|ReviewTermMalformed) {
            return null;
        }
    }

    // In the order of the rounds, with null for a round without a row, because an older judgment must not pass for the newest one.
    /**
     * @param list<string> $rounds
     *
     * @return list<RecordedEvent|null>
     */
    private function judgingsOf(array $rounds): array
    {
        $rows = [];
        foreach ($this->ledger->readOfKindsMentioning(new Mentions(...$rounds), LedgerEventKind::JudgeDone) as $recorded) {
            $rows[PayloadFields::of($recorded)->text('round') ?? ''] = $recorded;
        }

        return array_map(static fn (string $round): ?RecordedEvent => $rows[$round] ?? null, $rounds);
    }

    // A row that does not decode withdraws too, because it may be the hand-over. Any other judgment does so only after a `merge`, because a head a person verified and handed over never had one to lose.
    /**
     * @param list<RecordedEvent|null> $earlier
     */
    private function withdraws(RecordedEvent $newest, array $earlier): bool
    {
        $judged = $this->payloads->of($newest, VerdictStepDone::class);

        return match (true) {
            !$judged instanceof VerdictStepDone, BudgetOutcome::HandOver === $judged->budget => true,
            BudgetOutcome::Merge === $judged->budget => false,
            default => array_any($earlier, $this->saysMerge(...)),
        };
    }

    private function saysMerge(?RecordedEvent $judging): bool
    {
        return $judging instanceof RecordedEvent && BudgetOutcome::Merge === $this->payloads->of($judging, VerdictStepDone::class)?->budget;
    }
}
