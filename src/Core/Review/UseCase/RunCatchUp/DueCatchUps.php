<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RunCatchUp;

use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\LedgerPayloads;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Review\Contract\CatchUpDue;
use Intakt\Core\Review\Contract\CatchUpEnded;
use Intakt\Core\Review\Contract\CatchUpRunRequested;
use Intakt\Core\Review\Contract\CatchUpState;
use Intakt\Core\Review\Contract\CatchUpStates;
use Intakt\Core\Review\Contract\CatchUpTaskSettled;
use Intakt\Core\Review\Contract\CatchUpTaskUnfiled;
use Override;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

#[AsAlias(CatchUpStates::class)]
final readonly class DueCatchUps implements CatchUpStates
{
    public function __construct(
        private Ledger $ledger,
        private LedgerPayloads $payloads,
    ) {
    }

    #[Override]
    public function queueFirst(): array
    {
        $queued = [];
        $others = [];
        foreach ($this->histories() as $catchUp) {
            if ($catchUp->nextAttempt() instanceof CatchUpAttempt) {
                $queued[] = $catchUp->state();

                continue;
            }

            $others[] = $catchUp->state();
        }

        usort($others, static fn (CatchUpState $one, CatchUpState $other): int => $other->due->landedAt <=> $one->due->landedAt);

        return [...$queued, ...$others];
    }

    /**
     * @return list<CatchUpAttempt>
     */
    public function inOrder(): array
    {
        return array_values(array_filter(array_map(static fn (CatchUpHistory $catchUp): ?CatchUpAttempt => $catchUp->nextAttempt(), $this->histories())));
    }

    // Sensitive merges first, then the oldest landing; two of one landing keep the ledger's order, because the sort is stable. A retry keeps its landing's place, because a failed review leaves the merged change as unreviewed as before.
    /**
     * @return list<CatchUpHistory>
     */
    public function histories(): array
    {
        $due = [];
        $runs = [];
        $answered = [];
        $settled = [];
        $unfiled = [];
        foreach ($this->ledger->readOfKinds(LedgerEventKind::CatchUpDue, LedgerEventKind::CatchUpEnded, LedgerEventKind::CatchUpRunRequested, LedgerEventKind::CatchUpTaskSettled, LedgerEventKind::CatchUpTaskUnfiled) as $recorded) {
            $catchUp = $this->catchUpOf($recorded);
            match ($recorded->event->kind) {
                LedgerEventKind::CatchUpEnded => $runs[$catchUp][] = new RecordedRun($this->payloads->of($recorded, CatchUpEnded::class), $recorded->recordedAt),
                LedgerEventKind::CatchUpRunRequested => $answered[$catchUp][] = $this->payloads->of($recorded, CatchUpRunRequested::class)?->failedRun,
                LedgerEventKind::CatchUpTaskSettled => $settled[$catchUp][] = $this->settledTaskOf($recorded),
                LedgerEventKind::CatchUpTaskUnfiled => $unfiled[$catchUp][] = $this->payloads->of($recorded, CatchUpTaskUnfiled::class),
                default => $due[$catchUp] = $this->payloads->of($recorded, CatchUpDue::class),
            };
        }

        $histories = [];
        foreach (array_filter($due) as $catchUp => $landed) {
            $histories[] = new CatchUpHistory(
                $landed,
                $runs[$catchUp] ?? [],
                array_values(array_filter($answered[$catchUp] ?? [], is_string(...))),
                array_values(array_filter($settled[$catchUp] ?? [])),
                array_values(array_filter($unfiled[$catchUp] ?? [])),
            );
        }

        usort($histories, static fn (CatchUpHistory $one, CatchUpHistory $other): int => [$other->due->sensitive, $one->due->landedAt] <=> [$one->due->sensitive, $other->due->landedAt]);

        return $histories;
    }

    // By the two ids alone, so a result row whose other fields a later release cannot read still counts for its catch-up.
    private function catchUpOf(RecordedEvent $recorded): string
    {
        $fields = PayloadFields::of($recorded);

        return json_encode([$fields->text('round'), $fields->text('reviewer')], JSON_THROW_ON_ERROR);
    }

    private function settledTaskOf(RecordedEvent $recorded): ?CatchUpTaskSettled
    {
        $settled = $this->payloads->of($recorded, CatchUpTaskSettled::class);

        return true === $settled?->namesOneOutcome() ? $settled : null;
    }
}
