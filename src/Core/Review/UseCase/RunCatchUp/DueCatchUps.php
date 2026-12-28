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

final readonly class DueCatchUps
{
    public function __construct(
        private Ledger $ledger,
        private LedgerPayloads $payloads,
    ) {
    }

    // Sensitive merges first, then the oldest landing; two of one landing keep the ledger's order, because the sort is stable. A retry keeps its landing's place, because a failed review leaves the merged change as unreviewed as before.
    /**
     * @return list<CatchUpAttempt>
     */
    public function inOrder(): array
    {
        $due = [];
        $runs = [];
        foreach ($this->ledger->readOfKinds(LedgerEventKind::CatchUpDue, LedgerEventKind::CatchUpEnded) as $recorded) {
            $catchUp = $this->catchUpOf($recorded);
            if (LedgerEventKind::CatchUpEnded === $recorded->event->kind) {
                $runs[$catchUp][] = $this->payloads->of($recorded, CatchUpEnded::class);
            } else {
                $due[$catchUp] = $this->payloads->of($recorded, CatchUpDue::class);
            }
        }

        $waiting = [];
        foreach (array_filter($due) as $catchUp => $landed) {
            $waiting[] = CatchUpAttempt::after($landed, $runs[$catchUp] ?? []);
        }

        $waiting = array_values(array_filter($waiting));
        usort($waiting, static fn (CatchUpAttempt $one, CatchUpAttempt $other): int => [$other->due->sensitive, $one->due->landedAt] <=> [$one->due->sensitive, $other->due->landedAt]);

        return $waiting;
    }

    // By the two ids alone, so a result row whose other fields a later release cannot read still counts for its catch-up.
    private function catchUpOf(RecordedEvent $recorded): string
    {
        $fields = PayloadFields::of($recorded);

        return json_encode([$fields->text('round'), $fields->text('reviewer')], JSON_THROW_ON_ERROR);
    }
}
