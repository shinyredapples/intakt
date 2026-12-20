<?php

declare(strict_types=1);

namespace Intakt\Core\Merge\UseCase\Land;

use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Merge\Contract\LandingRelease;
use Intakt\Core\Merge\Domain\ChangeHead;
use Intakt\Core\Merge\Infrastructure\LandingJobLocks;
use Intakt\Core\Merge\Infrastructure\LandingSlots;
use Intakt\Core\Merge\Infrastructure\LandingTurns;
use Intakt\Core\Platform\Contract\AsCommandHandler;
use Symfony\Component\Clock\ClockInterface;

// Records the hand-off only, because parts 2 to 4 of #344 add the re-read, main merge and fast-forward.
#[AsCommandHandler(handles: Land::class)]
final readonly class LandHandler
{
    public function __construct(
        private LandingSlots $slots,
        private LandingTurns $turns,
        private LandingJobLocks $locks,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(Land $land): void
    {
        $lock = $this->locks->acquireFor($land->project);

        try {
            if (!$this->slots->markJobStarted($land->project, $land->turn, $this->clock->now())) {
                return;
            }

            $this->slots->inTurnOf($land->project, fn () => $this->recordTheHandOffAndGiveTheSlotBack($land));
        } finally {
            $lock->release();
        }
    }

    // Commit the record and release together so a retry after a crash cannot record the hand-off twice.
    private function recordTheHandOffAndGiveTheSlotBack(Land $land): void
    {
        if (!$this->slots->freeTurn($land->project, $land->turn)) {
            return;
        }

        $this->turns->record(LedgerEventKind::LandingHandedOff, $land->project, ['change' => $land->change, 'head' => $land->head]);
        $this->turns->handOnFreed(new ChangeHead($land->project, $land->change, $land->head), LandingRelease::Merged);
    }
}
