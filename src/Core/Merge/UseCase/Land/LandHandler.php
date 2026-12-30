<?php

declare(strict_types=1);

namespace Intakt\Core\Merge\UseCase\Land;

use DateTimeImmutable;
use Intakt\Core\Budget\Contract\StartGuard;
use Intakt\Core\Git\Contract\BranchMerge;
use Intakt\Core\Merge\Contract\LandingRelease;
use Intakt\Core\Merge\Domain\LandingRefusal;
use Intakt\Core\Merge\Infrastructure\LandingJobLocks;
use Intakt\Core\Merge\Infrastructure\LandingSlots;
use Intakt\Core\Platform\Contract\AsCommandHandler;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Symfony\Component\Clock\ClockInterface;

// One delivery takes the head as far as the forge allows and a held job comes back for the rest, because CI on the merged head outlasts any worker's turn.
#[AsCommandHandler(handles: Land::class)]
final readonly class LandHandler
{
    public function __construct(
        private LandingSlots $slots,
        private LandingJobLocks $locks,
        private ClockInterface $clock,
        private StartGuard $guard,
        private LastMergeOfMain $lastMerge,
        private MergedHead $mergedHead,
        private MainPush $mainPush,
        private TurnEnd $ends,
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
        } catch (OwnerAnswersNotRecorded) {
            // Kept as well, because the lock is held for one publication or watcher step and the owner may have withdrawn nothing.
            $this->comeBackLater($land, LandingHeld::untilTheOwnersAnswersAreRecorded($land->project));
        } catch (ForgeWriteFailed) {
            // Kept too, because a push to main or a read of it that could not run says nothing about the head either.
            $this->comeBackLater($land, LandingHeld::untilMainAnswers($land->project));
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
    /**
     * @throws ForgeRateLimited
     * @throws ForgeWriteFailed
     * @throws LandingTurnEnded
     * @throws OwnerAnswersNotRecorded
     */
    private function landInItsTurn(Land $land, DateTimeImmutable $readyAt, ?string $merged): void
    {
        if ($this->mainPush->settlesAnEarlierPush($land)) {
            return;
        }

        $head = $merged ?? $this->lastMerge->into($land, $readyAt);
        if (null === $head) {
            return;
        }

        $this->endOrComeBack($land, is_string($head) ? $this->mergedHead->outcomeOf($land, $readyAt, $head) : $head);
    }

    // Null while CI of the merged head is undecided, so the job waits for it outside the worker.
    /**
     * @throws ForgeRateLimited
     * @throws ForgeWriteFailed
     * @throws LandingTurnEnded
     */
    private function endOrComeBack(Land $land, BranchMerge|LandingRefusal|LandingRelease|null $outcome): void
    {
        if (null === $outcome) {
            $this->comeBackLater($land, LandingHeld::untilTheMergedHeadIsDecided($land->project));

            return;
        }

        if (!$outcome instanceof BranchMerge) {
            $this->slots->inTurnOf($land->project, fn () => $this->ends->giveTheSlotBack($land, $outcome));

            return;
        }

        // Asked again, because the reads and git's fetches since the job began take long enough for a drain or a halt to start.
        $decision = $this->guard->decideMerge();
        if (!$decision->admits()) {
            $this->comeBackLater($land, LandingHeld::by($decision, $land->project));

            return;
        }

        if (!$this->mainPush->lands($land, $outcome)) {
            $this->comeBackLater($land, LandingHeld::untilMainAnswers($land->project));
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
