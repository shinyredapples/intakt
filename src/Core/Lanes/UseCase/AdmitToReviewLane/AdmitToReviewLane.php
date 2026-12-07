<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\AdmitToReviewLane;

use Intakt\Core\Lanes\Domain\HeadLook;
use Intakt\Core\Lanes\Domain\LookedHead;
use Intakt\Core\Lanes\Domain\ReviewAdmission;
use Intakt\Core\Lanes\Domain\ReviewLaneHead;
use Intakt\Core\Lanes\Infrastructure\ReviewLaneHeads;
use Intakt\Core\Lanes\UseCase\LookAtQueuedHead\LookAtQueuedHead;
use LogicException;
use NoDiscard;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Lock\LockFactory;

// Looks at the due heads before it asks for the lane lock, because a wait for CI holds no lock: see docs/design/05-architecture/08-merge.md.
final readonly class AdmitToReviewLane
{
    public const string LANE_LOCK = 'lanes-review-lane';
    // 60 seconds because it is the watcher's interval for reading a pending head again; the design's backing-off re-checks are not built.
    private const int LOOK_AGAIN_AFTER_SECONDS = 60;

    public function __construct(
        private LookAtQueuedHead $look,
        private ReviewLaneHeads $heads,
        private ReviewAdmission $admission,
        private LockFactory $locks,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return list<ReviewLaneHead>
     */
    #[NoDiscard]
    public function __invoke(int $freeSlots): array
    {
        $looked = $this->lookAtDueHeads();
        $now = $this->clock->now();
        $chosen = $this->admission->take($looked, $now, $freeSlots);
        $taken = $this->takeUnderTheLaneLock($this->lookOf($chosen, $looked));
        $this->lookAgainLaterAtPending($looked, $chosen);

        return $taken;
    }

    /**
     * @return list<LookedHead>
     */
    private function lookAtDueHeads(): array
    {
        return array_map(
            fn (ReviewLaneHead $queued): LookedHead => new LookedHead($queued, ($this->look)($queued)),
            $this->heads->due($this->clock->now()),
        );
    }

    /**
     * @param list<ReviewLaneHead> $chosen
     * @param list<LookedHead>     $looked
     *
     * @return list<LookedHead>
     */
    private function lookOf(array $chosen, array $looked): array
    {
        return array_map(
            static fn (ReviewLaneHead $head): LookedHead => array_find($looked, static fn (LookedHead $candidate): bool => $candidate->head === $head) ?? throw new LogicException('A chosen head was not looked at.'),
            $chosen,
        );
    }

    /**
     * @param list<LookedHead> $chosen
     *
     * @return list<ReviewLaneHead>
     */
    private function takeUnderTheLaneLock(array $chosen): array
    {
        if ([] === $chosen) {
            return [];
        }

        $lock = $this->locks->createLock(self::LANE_LOCK);

        // Tried without waiting, because a turn has a time budget and a chosen head left alone stays due for the next turn.
        if (!$lock->acquire(false)) {
            return [];
        }

        try {
            // Taken by id and by the CI each was chosen on, because a turn that chose the same head, a push that replaced it, or a newer look may have come first.
            return $this->heads->takeAllForReview($chosen);
        } finally {
            $lock->release();
        }
    }

    // Chosen heads keep their time even when the lock was busy, so they stay due for the next turn.
    /**
     * @param list<LookedHead>     $looked
     * @param list<ReviewLaneHead> $chosen
     */
    private function lookAgainLaterAtPending(array $looked, array $chosen): void
    {
        $later = $this->clock->now()->modify(sprintf('+%d seconds', self::LOOK_AGAIN_AFTER_SECONDS));

        foreach ($looked as $head) {
            if (HeadLook::Pending === $head->look && !in_array($head->head, $chosen, true)) {
                $this->heads->lookAgainAtWhileUnmarked($head->head, $later);
            }
        }
    }
}
