<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\ReviewChange;

use Closure;
use DateTimeImmutable;
use Generator;
use Intakt\Core\Budget\Contract\Cost;
use Intakt\Core\Budget\Contract\Prices;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\LedgerPayloads;
use Intakt\Core\Ledger\Contract\Mentions;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Ledger\Contract\RecordedEvents;
use Intakt\Core\Review\Contract\ApprovalProof;
use Intakt\Core\Review\Contract\Decision;
use Intakt\Core\Review\Contract\DroppedFinding;
use Intakt\Core\Review\Contract\ModelNames;
use Intakt\Core\Review\Contract\QuorumPolicy;
use Intakt\Core\Review\Contract\ReviewerBlocked;
use Intakt\Core\Review\Contract\ReviewerFailed;
use Intakt\Core\Review\Contract\ReviewerStarted;
use Intakt\Core\Review\Contract\ReviewerStopped;
use Intakt\Core\Review\Contract\ReviewStarted;
use Intakt\Core\Review\Contract\RoundCost;
use Intakt\Core\Review\Contract\RoundCostList;
use Intakt\Core\Review\Contract\RoundCosts;
use Intakt\Core\Review\Contract\RoundTokens;
use Intakt\Core\Review\Contract\VerdictReceived;
use Intakt\Core\Review\Contract\VerdictStepDone;
use Intakt\Plugin\SymfonyAiVendor\Contract\TokenFigures;
use Intakt\Plugin\SymfonyAiVendor\Contract\TokenUsageRow;
use Intakt\Plugin\SymfonyAiVendor\Contract\UsageSettled;
use Intakt\Plugin\SymfonyAiVendor\Contract\UsageStarted;
use Intakt\Plugin\SymfonyAiVendor\Contract\UsageUnsettled;

// Reads back, because the ledger is where the judge's act ids and the vendor's token usage are recorded.
final readonly class RoundLedgerReading implements RoundCosts
{
    public function __construct(
        private Ledger $ledger,
        private LedgerPayloads $payloads,
        private Prices $prices,
    ) {
    }

    // Null until the judge has answered; the act list is built from the whole record, because its act ids, cause links and notes belong together.
    public function judgeDoneOf(string $roundId): ?VerdictStepDone
    {
        foreach ($this->ledger->readOfKind(LedgerEventKind::JudgeDone) as $recorded) {
            $judged = $this->payloads->of($recorded, VerdictStepDone::class);

            if ($roundId === $judged?->round) {
                return $judged;
            }
        }

        return null;
    }

    // All of the round's votes at once, because a read per reviewer would scan the judge events once for each; none for a round judged before votes were counted, so its reviewers vote as their verdicts were given.
    /**
     * @return array<string, Decision>
     */
    public function votesOf(string $roundId): array
    {
        return $this->judgeDoneOf($roundId)->votes ?? [];
    }

    /**
     * @return list<DroppedFinding>
     */
    public function droppedOf(string $roundId): array
    {
        return $this->judgeDoneOf($roundId)->dropped ?? [];
    }

    // All of the round's proofs in one read, keyed by reviewer; the latest verdict of a reviewer decides, because a reviewer started again answers anew, and one without a proof has no key.
    /**
     * @return array<string, ApprovalProof>
     */
    public function proofsOf(string $roundId): array
    {
        $verdicts = array_filter(
            array_map(fn (RecordedEvent $recorded): ?VerdictReceived => $this->payloads->of($recorded, VerdictReceived::class), iterator_to_array($this->ledger->readOfKindsMentioning(new Mentions($roundId), LedgerEventKind::VerdictReceived), false)),
            static fn (?VerdictReceived $verdict): bool => $roundId === $verdict?->round,
        );
        $latest = [];

        foreach ($verdicts as $verdict) {
            $latest[$verdict->reviewer] = $verdict->proof;
        }

        return array_filter($latest);
    }

    // Null for a round whose start was recorded before the quorum was, so its outcome cannot be decided.
    public function quorumOf(string $roundId): ?QuorumPolicy
    {
        foreach ($this->ledger->readOfKind(LedgerEventKind::ReviewStarted) as $recorded) {
            $started = $this->payloads->of($recorded, ReviewStarted::class);

            if ($roundId === $started?->round) {
                return $started->quorum;
            }
        }

        return null;
    }

    public function tokensOf(string $roundId): RoundTokens
    {
        $recorded = $this->usageRowsOf($roundId);

        $starts = $this->startsFor($roundId, $recorded);

        return $this->tokensOfCalls($starts, $this->usagesByCall($recorded, $starts));
    }

    /**
     * @param list<string> $reviewerIds
     *
     * @return array<string, ReviewerFigures>
     */
    // The round's usage rows and its reviewer rows are read once for all of its reviewers, because a read per reviewer scanned the ledger again for each.
    public function figuresOfReviewers(string $roundId, array $reviewerIds): array
    {
        $recorded = $this->usageRowsOf($roundId);
        $starts = $this->startsFor($roundId, $recorded);
        $usages = $this->usagesByCall($recorded, $starts);
        $moments = $this->momentsOfReviewers($roundId);
        $figures = [];

        foreach ($reviewerIds as $reviewerId) {
            $calls = array_filter($starts, static fn (UsageStarted $started): bool => $reviewerId === $started->reviewer);
            $figures[$reviewerId] = new ReviewerFigures(
                $this->tokensOfCalls($calls, $usages),
                $this->millisecondsOf($moments[$reviewerId] ?? ['started' => [], 'ended' => []]),
                $this->modelsOfCalls($calls),
            );
        }

        return $figures;
    }

    public function costOf(string $roundId): Cost
    {
        return $this->costsOf($roundId)->of($roundId);
    }

    // The usage rows of all the rounds are read together, because a review page with several rounds read the ledger once more for each. Priced per call by the model its tier resolved to, because a round's reviewers and its judge may each run on another model, and the vendor's answer names none (Claude Code, Codex) or a dated snapshot. A call without usages, or without an ending row yet, is still priced, because its model's price may be unknown, and that must not read as zero. A usage without input tokens makes the cost unknown, because the output alone would read as the whole cost.
    public function costsOf(string ...$roundIds): RoundCostList
    {
        return $this->costsIn(new RecordedEvents($this->usageRowsOf(...$roundIds)), ...$roundIds);
    }

    public function costsIn(RecordedEvents $usage, string ...$roundIds): RoundCostList
    {
        $recorded = iterator_to_array($usage, false);
        $started = $this->startedByRound($roundIds, $recorded);
        $models = $this->roundsByCall($started);
        $costs = array_fill_keys($roundIds, Cost::none());
        $endedCalls = [];

        foreach ($this->endingsOf($recorded, $models) as $ended) {
            $endedCalls[$ended->call] = true;
            $this->addCall($costs, $models[$ended->call], fn (?string $model): Cost => $this->costOfEnding($ended, $model));
        }

        foreach ($started as $round => $calls) {
            $this->addCall($costs, [$round => null], fn (): Cost => $this->costOfUnendedCalls(array_diff_key($calls, $endedCalls)));
        }

        return new RoundCostList(array_map(static fn (int|string $round, Cost $cost): RoundCost => new RoundCost((string) $round, $cost), array_keys($costs), $costs));
    }

    /**
     * @return list<RecordedEvent>
     */
    // Only the rows of the rounds' calls, in two reads, because only a started row names its round and its ending rows name only the call, and reading the whole kind grew with every round the install ever ran until a worker ran out of memory.
    private function usageRowsOf(string ...$roundIds): array
    {
        $calls = $this->callsStartedIn($roundIds);

        return [] === $calls ? [] : iterator_to_array($this->ledger->readOfKindsMentioning($this->quoted($calls), LedgerEventKind::UsageRecorded), false);
    }

    /**
     * @param array<array-key, string> $roundIds
     *
     * @return list<string>
     */
    // The match is on the payload text, so each started row is decoded and its round checked again before its call counts.
    private function callsStartedIn(array $roundIds): array
    {
        $asked = array_flip($roundIds);
        $calls = [];

        foreach ($this->ledger->readOfKindsMentioning($this->quoted($roundIds), LedgerEventKind::UsageRecorded) as $row) {
            $started = $this->payloads->of($row, UsageStarted::class);

            if ('started' === $started?->phase && null !== $started->round && array_key_exists($started->round, $asked)) {
                $calls[] = $started->call;
            }
        }

        return array_values(array_unique($calls));
    }

    /**
     * @param array<array-key, string> $ids
     */
    // As JSON strings with their quotes, because a bare id would also match a longer id that starts with it.
    private function quoted(array $ids): Mentions
    {
        return new Mentions(...array_values(array_map(static fn (string $id): string => json_encode($id, JSON_THROW_ON_ERROR), $ids)));
    }

    /**
     * @param list<RecordedEvent> $recorded
     *
     * @return array<string, UsageStarted>
     */
    // Keyed by call id, because only the started row names the round, the reviewer and the model, so the settled or unsettled row that carries the tokens is tied to it by its call id.
    private function startsFor(string $roundId, array $recorded): array
    {
        $starts = [];

        foreach ($recorded as $row) {
            $started = $this->payloads->of($row, UsageStarted::class);

            if ('started' === $started?->phase && $roundId === $started->round) {
                $starts[$started->call] = $started;
            }
        }

        return $starts;
    }

    /**
     * @param array<array-key, string> $roundIds
     * @param list<RecordedEvent>      $recorded
     *
     * @return array<array-key, array<array-key, string|null>>
     */
    // By round and then call id, as startsFor() keys a round's calls, so each round keeps its own start order and a call id started in two rounds still counts in each.
    private function startedByRound(array $roundIds, array $recorded): array
    {
        $asked = array_flip($roundIds);
        $models = [];

        foreach ($recorded as $row) {
            $started = $this->payloads->of($row, UsageStarted::class);

            if ('started' === $started?->phase && null !== $started->round && array_key_exists($started->round, $asked)) {
                $models[$started->round][$started->call] = $started->model;
            }
        }

        return $models;
    }

    /**
     * @param array<array-key, array<array-key, string|null>> $started
     *
     * @return array<array-key, array<array-key, string|null>>
     */
    private function roundsByCall(array $started): array
    {
        $models = [];

        foreach ($started as $round => $calls) {
            foreach ($calls as $call => $model) {
                $models[$call][$round] = $model;
            }
        }

        return $models;
    }

    /**
     * @param list<RecordedEvent>         $recorded
     * @param array<string, UsageStarted> $calls
     *
     * @return array<string, list<TokenUsageRow>>
     */
    // Only the round's calls are kept, because the ledger holds the usage of every round and the rest would only be held in memory.
    private function usagesByCall(array $recorded, array $calls): array
    {
        $usages = [];

        foreach ($this->endingsOf($recorded, $calls) as $ended) {
            $usages[$ended->call] = [...$usages[$ended->call] ?? [], ...$ended->usages];
        }

        return $usages;
    }

    /**
     * @param list<RecordedEvent>     $recorded
     * @param array<array-key, mixed> $calls
     *
     * @return Generator<int, UsageSettled|UsageUnsettled>
     */
    // One decoded ending at a time, and only of the given calls, because the ledger holds the usage of every round and keeping the rest would grow with the ledger.
    private function endingsOf(array $recorded, array $calls): Generator
    {
        foreach ($recorded as $row) {
            $ended = $this->endingOf($row);

            if (null !== $ended && array_key_exists($ended->call, $calls)) {
                yield $ended;
            }
        }
    }

    /**
     * @param array<string, UsageStarted>        $calls
     * @param array<string, list<TokenUsageRow>> $usages
     */
    private function tokensOfCalls(array $calls, array $usages): RoundTokens
    {
        return RoundTokens::of(count($calls), $this->figuresOf(array_merge([], ...array_values(array_intersect_key($usages, $calls)))));
    }

    /**
     * @return array<string, array{started: list<DateTimeImmutable>, ended: list<DateTimeImmutable>}>
     */
    // Read once from the rows that name the round, because every reviewer row carries its round; the round is checked again, because the match is on the payload text.
    private function momentsOfReviewers(string $roundId): array
    {
        $moments = [];

        foreach ($this->ledger->readOfKindsMentioning(
            new Mentions($roundId),
            LedgerEventKind::ReviewerStarted,
            LedgerEventKind::VerdictReceived,
            LedgerEventKind::ReviewerFailed,
            LedgerEventKind::ReviewerStopped,
            LedgerEventKind::ReviewerBlocked,
        ) as $recorded) {
            $row = $this->reviewerRowOf($recorded);

            if (null === $row || $roundId !== $row->round) {
                continue;
            }

            $moments[$row->reviewer] ??= ['started' => [], 'ended' => []];
            $moments[$row->reviewer][$row instanceof ReviewerStarted ? 'started' : 'ended'][] = $recorded->recordedAt;
        }

        return $moments;
    }

    // A blocked reviewer has ended too, whatever blocked it, because it will answer no more.
    private function reviewerRowOf(RecordedEvent $recorded): ReviewerStarted|VerdictReceived|ReviewerFailed|ReviewerStopped|ReviewerBlocked|null
    {
        $payload = match ($recorded->event->kind) {
            LedgerEventKind::ReviewerStarted => ReviewerStarted::class,
            LedgerEventKind::VerdictReceived => VerdictReceived::class,
            LedgerEventKind::ReviewerFailed => ReviewerFailed::class,
            LedgerEventKind::ReviewerStopped => ReviewerStopped::class,
            LedgerEventKind::ReviewerBlocked => ReviewerBlocked::class,
            default => null,
        };

        return null === $payload ? null : $this->payloads->of($recorded, $payload);
    }

    /**
     * @param array{started: list<DateTimeImmutable>, ended: list<DateTimeImmutable>} $moments
     */
    // From the reviewer's first start to its last end in the ledger, in milliseconds, because the ledger's clock is the one the workers share; null while it has no end.
    private function millisecondsOf(array $moments): ?int
    {
        if ([] === $moments['started'] || [] === $moments['ended']) {
            return null;
        }

        return (int) max($moments['ended'])->format('Uv') - (int) min($moments['started'])->format('Uv');
    }

    /**
     * @param array<string, UsageStarted> $calls
     */
    // Each model once, in the order the reviewer's calls started, because a substitute provider may answer some of its calls; a call started before the model was kept names none.
    private function modelsOfCalls(array $calls): ModelNames
    {
        $models = array_filter(array_map(static fn (UsageStarted $started): ?string => $started->model, $calls), static fn (?string $model): bool => null !== $model);

        return new ModelNames(...array_values(array_unique($models)));
    }

    // Tried as settled first, because an unsettled row also reads into UsageSettled and only its phase tells the two apart.
    private function endingOf(RecordedEvent $row): UsageSettled|UsageUnsettled|null
    {
        $settled = $this->payloads->of($row, UsageSettled::class);

        if ('settled' === $settled?->phase) {
            return $settled;
        }

        $unsettled = $this->payloads->of($row, UsageUnsettled::class);

        return 'unsettled' === $unsettled?->phase ? $unsettled : null;
    }

    private function costOfEnding(UsageSettled|UsageUnsettled $ended, ?string $model): Cost
    {
        $cost = $this->prices->costOf($model, $this->figuresOf($ended->usages));

        return array_any($ended->usages, static fn (TokenUsageRow $usage): bool => null === $usage->prompt) ? $cost->plus(Cost::unknown()) : $cost;
    }

    /**
     * @param array<array-key, Cost>        $costs
     * @param array<array-key, string|null> $rounds
     * @param Closure(?string): Cost        $cost
     */
    // Added in place to each round that started the call, with that round's model, because a call id started in two rounds counts in each.
    private function addCall(array &$costs, array $rounds, Closure $cost): void
    {
        foreach ($rounds as $round => $model) {
            $costs[$round] = $costs[$round]->plus($cost($model));
        }
    }

    /**
     * @param array<array-key, string|null> $calls
     */
    private function costOfUnendedCalls(array $calls): Cost
    {
        return array_reduce($calls, fn (Cost $sum, ?string $model): Cost => $sum->plus($this->costOfUnended($model)), Cost::none());
    }

    // Priced as zero tokens, because a call still running or cut off before its ending row recorded none, yet a model without a price must still read as unknown.
    private function costOfUnended(?string $model): Cost
    {
        return $this->prices->costOf($model, TokenFigures::none());
    }

    /**
     * @param list<TokenUsageRow> $usages
     */
    private function figuresOf(array $usages): TokenFigures
    {
        return array_reduce($usages, static fn (TokenFigures $sum, TokenUsageRow $usage): TokenFigures => $sum->plus($usage->figures()), TokenFigures::none());
    }
}
