<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RunCatchUp;

use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\LedgerPayloads;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Review\Contract\CatchUpDue;

final readonly class DueCatchUps
{
    public function __construct(
        private Ledger $ledger,
        private LedgerPayloads $payloads,
    ) {
    }

    // Sensitive merges first, then the oldest landing; two of one landing keep the ledger's order, because the sort is stable. One that ended is left out whatever its result.
    /**
     * @return list<CatchUpDue>
     */
    public function inOrder(): array
    {
        $due = [];
        $ended = [];
        foreach ($this->ledger->readOfKinds(LedgerEventKind::CatchUpDue, LedgerEventKind::CatchUpEnded) as $recorded) {
            $catchUp = $this->catchUpOf($recorded);
            if (LedgerEventKind::CatchUpEnded === $recorded->event->kind) {
                $ended[$catchUp] = true;
            } else {
                $due[$catchUp] = $this->payloads->of($recorded, CatchUpDue::class);
            }
        }

        $waiting = array_values(array_filter(array_diff_key($due, $ended)));
        usort($waiting, static fn (CatchUpDue $one, CatchUpDue $other): int => [$other->sensitive, $one->landedAt] <=> [$one->sensitive, $other->landedAt]);

        return $waiting;
    }

    // By the two ids alone, so a result row whose other fields a later release cannot read still ends its catch-up.
    private function catchUpOf(RecordedEvent $recorded): string
    {
        $fields = PayloadFields::of($recorded);

        return json_encode([$fields->text('round'), $fields->text('reviewer')], JSON_THROW_ON_ERROR);
    }
}
