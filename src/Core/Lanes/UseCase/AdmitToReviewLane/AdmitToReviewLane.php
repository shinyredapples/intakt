<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\AdmitToReviewLane;

use DateTimeImmutable;
use Intakt\Core\Lanes\Domain\LookedAtHead;
use Intakt\Core\Lanes\Domain\ReviewAdmission;
use Intakt\Core\Lanes\Domain\ReviewLaneHead;
use Intakt\Core\Lanes\Infrastructure\ReviewLaneHeads;
use Intakt\Core\Lanes\UseCase\LookAtQueuedHead\LookAtQueuedHead;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Lock\LockFactory;

// The lane lock is asked for only after every due head was looked at, so a wait for CI holds no review slot and no lane lock: see docs/design/05-architecture/08-merge.md (Waiting for CI).
final readonly class AdmitToReviewLane
{
    public const string LANE_LOCK = 'review-lane';
    // 30 seconds because it is the first delay of the pending-aware re-checks in docs/design/05-architecture/08-merge.md.
    private const int LOOK_AGAIN_AFTER_SECONDS = 30;

    public function __construct(
        private LookAtQueuedHead $look,
        private ReviewLaneHeads $heads,
        private ClockInterface $clock,
        private LockFactory $locks,
    ) {
    }

    /**
     * @return list<ReviewLaneHead>
     */
    public function __invoke(int $freeSlots): array
    {
        $looked = $this->lookAtDueHeads($this->clock->now());
        // Read after the CI reads, because they can take long: a head that reached 30 minutes during them is admitted, and a look-again time is never already past.
        $now = $this->clock->now();
        $admission = new ReviewAdmission($looked, $now);
        $lookAgainAt = $now->modify(sprintf('+%d seconds', self::LOOK_AGAIN_AFTER_SECONDS));
        $lock = $this->locks->createLock(self::LANE_LOCK);

        // Tried without waiting, because the turn that holds the lock is taking heads already, and the chosen ones stay due for the next turn.
        if (!$lock->acquire(false)) {
            $this->heads->inOneTransaction(fn () => $this->lookAgainLater($admission->waitingApartFrom($admission->chosenFor($freeSlots)), $lookAgainAt));

            return [];
        }

        // The takes and the look-again times are written together, so a failed write never takes a head out of the queue without handing it to the caller.
        try {
            return $this->heads->inOneTransaction(function () use ($admission, $freeSlots, $lookAgainAt): array {
                $taken = $this->take($admission->inTakingOrder(), $freeSlots);
                $this->lookAgainLater($admission->waitingApartFrom($taken), $lookAgainAt);

                return $taken;
            });
        } finally {
            $lock->release();
        }
    }

    /**
     * @return list<LookedAtHead>
     */
    private function lookAtDueHeads(DateTimeImmutable $now): array
    {
        return array_map(
            fn (ReviewLaneHead $queued): LookedAtHead => new LookedAtHead($queued, ($this->look)($queued)),
            $this->heads->due($now),
        );
    }

    /**
     * @param list<ReviewLaneHead> $waiting
     */
    private function lookAgainLater(array $waiting, DateTimeImmutable $at): void
    {
        foreach ($waiting as $head) {
            $this->heads->lookAgainAt($head, $at);
        }
    }

    // A head replaced since its look is not taken, so its slot goes to the next head in the order instead of staying idle.
    /**
     * @param list<ReviewLaneHead> $order
     *
     * @return list<ReviewLaneHead>
     */
    private function take(array $order, int $freeSlots): array
    {
        $taken = [];

        foreach ($order as $head) {
            if (count($taken) >= $freeSlots) {
                break;
            }

            if ($this->heads->takeForReview($head)) {
                $taken[] = $head;
            }
        }

        return $taken;
    }
}
