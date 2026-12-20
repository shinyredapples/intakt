<?php

declare(strict_types=1);

namespace Intakt\Core\Merge\UseCase\Land;

use DateTimeImmutable;
use Intakt\Core\Budget\Contract\StartGuard;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Merge\Contract\LandingRelease;
use Intakt\Core\Merge\Domain\ChangeHead;
use Intakt\Core\Merge\Domain\LandingRefusal;
use Intakt\Core\Merge\Infrastructure\LandingJobLocks;
use Intakt\Core\Merge\Infrastructure\LandingSlots;
use Intakt\Core\Merge\Infrastructure\LandingTurns;
use Intakt\Core\Platform\Contract\AsCommandHandler;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Symfony\Component\Clock\ClockInterface;

// Re-reads and records the hand-off only, because parts 3 and 4 of #344 add the main merge and the fast-forward.
#[AsCommandHandler(handles: Land::class)]
final readonly class LandHandler
{
    public function __construct(
        private LandingSlots $slots,
        private LandingTurns $turns,
        private LandingJobLocks $locks,
        private ClockInterface $clock,
        private StartGuard $guard,
        private LandingReadiness $readiness,
    ) {
    }

    public function __invoke(Land $land): void
    {
        $lock = $this->locks->acquireFor($land->project);

        try {
            $this->land($land);
        } finally {
            $lock->release();
        }
    }

    // The forge reads run outside the transaction, so a slow forge never holds the project's row lock; the turn check at the end keeps a stale job off a newer turn.
    private function land(Land $land): void
    {
        if ($this->slots->holderOf($land->project)?->turn !== $land->turn) {
            return;
        }

        $this->waitWhileMergesAreHeld($land);

        $readyAt = $this->slots->readyAtOf($land->project, $land->change, $land->head);
        if (!$readyAt instanceof DateTimeImmutable || !$this->slots->markJobStarted($land->project, $land->turn, $this->clock->now())) {
            return;
        }

        $refusal = $this->readAgain($land, $readyAt);
        $this->slots->inTurnOf($land->project, fn () => $this->recordTheOutcomeAndGiveTheSlotBack($land, $refusal));
    }

    // Before the job counts as started, so the timed check never takes a held job for a dead one.
    private function waitWhileMergesAreHeld(Land $land): void
    {
        $decision = $this->guard->decideMerge();
        if (!$decision->admits()) {
            throw LandingHeld::by($decision, $land->project);
        }
    }

    // A rate limit says nothing about the head, so the head keeps the slot and the job waits for the reset instead of being refused.
    private function readAgain(Land $land, DateTimeImmutable $readyAt): ?LandingRefusal
    {
        try {
            return $this->readiness->refusalOf($land, $readyAt);
        } catch (ForgeRateLimited $limit) {
            $this->slots->markJobWaiting($land->project, $land->turn);

            throw LandingHeld::untilReset($limit, $land->project, $this->clock->now());
        }
    }

    // Commit the record and release together so a retry after a crash cannot record the outcome twice.
    private function recordTheOutcomeAndGiveTheSlotBack(Land $land, ?LandingRefusal $refusal): void
    {
        if (!$this->slots->freeTurn($land->project, $land->turn)) {
            return;
        }

        $landing = new ChangeHead($land->project, $land->change, $land->head);
        if ($refusal instanceof LandingRefusal) {
            $this->turns->record(LedgerEventKind::LandingRefused, $land->project, ['change' => $land->change, 'head' => $land->head, 'cause' => $refusal->value]);
            $this->turns->handOnFreed($landing, LandingRelease::NoLongerReady);

            return;
        }

        $this->turns->record(LedgerEventKind::LandingHandedOff, $land->project, ['change' => $land->change, 'head' => $land->head]);
        $this->turns->handOnFreed($landing, LandingRelease::Merged);
    }
}
