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

// A stub that records the hand-off and gives the slot back as merged, because the re-read, the merge of main and the fast-forward arrive with the later parts of #344.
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
            if (!$this->slots->markJobStarted(new ChangeHead($land->project, $land->change, $land->head), $this->clock->now())) {
                return;
            }

            $this->slots->inTurnOf($land->project, fn () => $this->recordTheHandOffAndGiveTheSlotBack($land));
        } finally {
            $lock->release();
        }
    }

    // One transaction for the record and the release, because a job killed in between and handed out again must record the hand-off once: either both are stored and the slot no longer names this head, or neither is.
    private function recordTheHandOffAndGiveTheSlotBack(Land $land): void
    {
        if (!$this->slots->free($land->project, $land->change, $land->head)) {
            return;
        }

        $this->turns->record(LedgerEventKind::LandingHandedOff, $land->project, ['change' => $land->change, 'head' => $land->head]);
        $this->turns->handOnFreed(new ChangeHead($land->project, $land->change, $land->head), LandingRelease::Merged);
    }
}
