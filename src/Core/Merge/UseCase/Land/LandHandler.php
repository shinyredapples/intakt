<?php

declare(strict_types=1);

namespace Intakt\Core\Merge\UseCase\Land;

use DateTimeImmutable;
use Intakt\Core\Budget\Contract\StartGuard;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Merge\Contract\LandingRelease;
use Intakt\Core\Merge\Domain\LandingRefusal;
use Intakt\Core\Merge\Infrastructure\LandingJobLocks;
use Intakt\Core\Merge\Infrastructure\LandingSlots;
use Intakt\Core\Merge\Infrastructure\LandingTurns;
use Intakt\Core\Platform\Contract\AsCommandHandler;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Symfony\Component\Clock\ClockInterface;

// One delivery takes the head as far as the forge allows and a held job comes back for the rest, because CI on the merged head outlasts any worker's turn; the fast-forward of main comes with part 4 of #344.
#[AsCommandHandler(handles: Land::class)]
final readonly class LandHandler
{
    public function __construct(
        private LandingSlots $slots,
        private LandingTurns $turns,
        private LandingJobLocks $locks,
        private ClockInterface $clock,
        private StartGuard $guard,
        private LastMergeOfMain $lastMerge,
        private MergedHead $mergedHead,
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
        $holder = $this->slots->holderOf($land->project);
        if ($holder?->turn !== $land->turn) {
            return;
        }

        $this->waitWhileMergesAreHeld($land);

        $readyAt = $this->slots->readyAtOf($land->project, $land->change, $land->head);
        if (!$readyAt instanceof DateTimeImmutable || !$this->slots->markJobStarted($land->project, $land->turn, $this->clock->now())) {
            return;
        }

        try {
            $this->landInItsTurn($land, $readyAt, $holder->mergeOfThisTurn());
        } catch (LandingTurnEnded) {
            // The slot belongs to another head by now, so this job has nothing left to land or to retry.
            return;
        } catch (ForgeRateLimited $limit) {
            // Kept in the slot, because a rate limit says nothing about the head.
            $this->comeBackLater($land, LandingHeld::untilReset($limit, $land->project, $this->clock->now()));
        }
    }

    // Before the job counts as started, so the timed check never takes a held job for a dead one.
    private function waitWhileMergesAreHeld(Land $land): void
    {
        $decision = $this->guard->decideMerge();
        if (!$decision->admits()) {
            throw LandingHeld::by($decision, $land->project);
        }
    }

    // A turn that already recorded its merge goes on with it, so a job delivered again never merges main twice.
    private function landInItsTurn(Land $land, DateTimeImmutable $readyAt, ?string $merged): void
    {
        $head = $merged ?? $this->lastMerge->into($land, $readyAt);
        if (null === $head) {
            return;
        }

        $this->endOrComeBack($land, is_string($head) ? $this->mergedHead->outcomeOf($land, $readyAt, $head) : $head);
    }

    // Null while CI of the merged head is undecided, so the job waits for it outside the worker.
    private function endOrComeBack(Land $land, LandingRefusal|LandingRelease|null $outcome): void
    {
        if (null === $outcome) {
            $this->comeBackLater($land, LandingHeld::untilTheMergedHeadIsDecided($land->project));

            return;
        }

        $this->giveTheSlotBack($land, $outcome);
    }

    // Commit the record and release together so a retry after a crash cannot record the outcome twice.
    private function giveTheSlotBack(Land $land, LandingRefusal|LandingRelease $outcome): void
    {
        $this->slots->inTurnOf($land->project, function () use ($land, $outcome): void {
            $holder = $this->slots->holderOf($land->project);
            if ($holder?->turn !== $land->turn || !$this->slots->freeTurn($land->project, $land->turn)) {
                return;
            }

            $this->recordTheOutcome($land, $outcome);
            $this->turns->handOnFreed($holder, $outcome instanceof LandingRefusal ? LandingRelease::NoLongerReady : $outcome);
        });
    }

    // A failed merged head has no line of its own, because its release already names the reason.
    private function recordTheOutcome(Land $land, LandingRefusal|LandingRelease $outcome): void
    {
        if ($outcome instanceof LandingRefusal) {
            $this->turns->record(LedgerEventKind::LandingRefused, $land->project, ['change' => $land->change, 'head' => $land->head, 'cause' => $outcome->value]);
        }

        if (LandingRelease::Merged === $outcome) {
            $this->turns->record(LedgerEventKind::LandingHandedOff, $land->project, ['change' => $land->change, 'head' => $land->head]);
        }
    }

    // The start mark goes first, because a waiting job holds no lock and the timed check would take it for a dead one. A turn that ended during the slow reads is not retried, because its job has nothing left to land.
    private function comeBackLater(Land $land, LandingHeld $held): void
    {
        if ($this->slots->holderOf($land->project)?->turn !== $land->turn) {
            return;
        }

        $this->slots->markJobWaiting($land->project, $land->turn);

        throw $held;
    }
}
