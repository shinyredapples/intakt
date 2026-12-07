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
        $chosen = $this->lookOf($this->admission->take($looked, $now, $freeSlots), $looked);
        $backups = $this->lookOf($this->admission->take($this->without($looked, $chosen), $now, count($chosen)), $looked);
        // Before the take commits, so a failing write cannot leave heads removed and unreported; chosen heads and their backups keep their time.
        $this->lookAgainLaterAtPending($looked, array_map(static fn (LookedHead $kept): ReviewLaneHead => $kept->head, [...$chosen, ...$backups]));

        return $this->takeUnderTheLaneLock($chosen, $backups);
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
     * @param list<LookedHead> $looked
     * @param list<LookedHead> $excluded
     *
     * @return list<LookedHead>
     */
    private function without(array $looked, array $excluded): array
    {
        return array_values(array_filter(
            $looked,
            static fn (LookedHead $candidate): bool => !array_find($excluded, static fn (LookedHead $other): bool => $other->head === $candidate->head) instanceof LookedHead,
        ));
    }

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

    /**
     * @param list<LookedHead> $chosen
     * @param list<LookedHead> $backups
     *
     * @return list<ReviewLaneHead>
     */
    private function takeUnderTheLaneLock(array $chosen, array $backups): array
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
            $taken = $this->heads->takeAllForReview($chosen);
            $missing = count($chosen) - count($taken);

            // A chosen head a newer look invalidated must not idle its slot: the next eligible heads fill it.
            return 0 === $missing || [] === $backups
                ? $taken
                : [...$taken, ...$this->heads->takeAllForReview($this->lookOf($this->admission->take($backups, $this->clock->now(), $missing), $backups))];
        } finally {
            $lock->release();
        }
    }
}
