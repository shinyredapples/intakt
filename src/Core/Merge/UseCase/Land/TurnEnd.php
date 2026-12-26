<?php

declare(strict_types=1);

namespace Intakt\Core\Merge\UseCase\Land;

use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Merge\Contract\LandingRelease;
use Intakt\Core\Merge\Domain\LandingRefusal;
use Intakt\Core\Merge\Infrastructure\LandingSlots;
use Intakt\Core\Merge\Infrastructure\LandingTurns;

// Run inside LandingSlots::inTurnOf, because the record and the release must commit together or a retry after a crash would record the outcome twice.
final readonly class TurnEnd
{
    public function __construct(
        private LandingSlots $slots,
        private LandingTurns $turns,
    ) {
    }

    public function giveTheSlotBack(Land $land, LandingRefusal|LandingRelease $outcome): void
    {
        $holder = $this->slots->holderOf($land->project);
        if ($holder?->turn !== $land->turn || !$this->slots->freeTurn($land->project, $land->turn)) {
            return;
        }

        if ($outcome instanceof LandingRefusal) {
            $this->turns->record(LedgerEventKind::LandingRefused, $land->project, ['change' => $land->change, 'head' => $land->head, 'cause' => $outcome->value]);
        }

        $this->turns->handOnFreed($holder, $outcome instanceof LandingRefusal ? LandingRelease::NoLongerReady : $outcome);
    }
}
