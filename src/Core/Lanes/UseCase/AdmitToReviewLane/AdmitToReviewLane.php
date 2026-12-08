<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\AdmitToReviewLane;

use DateTimeImmutable;
use Intakt\Core\Lanes\Domain\HeadLook;
use Intakt\Core\Lanes\Domain\LookedHead;
use Intakt\Core\Lanes\Domain\ReviewAdmission;
use Intakt\Core\Lanes\Domain\ReviewLaneChoice;
use Intakt\Core\Lanes\Domain\ReviewLaneHead;
use Intakt\Core\Lanes\Infrastructure\ReviewLaneHeads;
use Intakt\Core\Lanes\UseCase\LookAtQueuedHead\LookAtQueuedHead;
use LogicException;
use NoDiscard;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Lock\LockFactory;

// Looks at the due heads before it asks for the lane lock, because a wait for CI holds no lock: see docs/design/05-architecture/08-merge.md. The admitted heads stay queued until ReviewLaneHeads::takeAdmitted() removes each in its round start's transaction, because the watcher defers a start or rolls it back and tries again on a later tick.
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
     * @return list<LookedHead>
     */
    #[NoDiscard]
    public function __invoke(int $freeSlots): array
    {
        $looked = $this->lookAtDueHeads();
        $now = $this->clock->now();
        $chosen = $this->lookOf($this->admission->take($looked, $now, $freeSlots), $looked);
        $rest = $this->without($looked, $chosen);
        $backups = $this->lookOf($this->admission->take($rest, $now, count($rest)), $looked);

        return $this->admitUnderTheLaneLock(new ReviewLaneChoice($chosen, $backups, $this->pendingOf($rest)), $now->modify(sprintf('+%d seconds', self::LOOK_AGAIN_AFTER_SECONDS)));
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

    // Chosen heads are left out, because a chosen head keeps its time even when the lane lock is busy.
    /**
     * @param list<LookedHead> $rest
     *
     * @return list<ReviewLaneHead>
     */
    private function pendingOf(array $rest): array
    {
        return array_values(array_map(
            static fn (LookedHead $looked): ReviewLaneHead => $looked->head,
            array_filter($rest, static fn (LookedHead $looked): bool => HeadLook::Pending === $looked->look),
        ));
    }

    /**
     * @return list<LookedHead>
     */
    private function admitUnderTheLaneLock(ReviewLaneChoice $choice, DateTimeImmutable $later): array
    {
        if ([] === $choice->chosen) {
            $this->heads->lookAgainAtAllWhileUnmarked($choice->pending, $later);

            return [];
        }

        $lock = $this->locks->createLock(self::LANE_LOCK);

        // Tried without waiting, because a turn has a time budget and a chosen head left alone stays due for the next turn.
        if (!$lock->acquire(false)) {
            $this->heads->lookAgainAtAllWhileUnmarked($choice->pending, $later);

            return [];
        }

        try {
            // Checked by id and by the CI each was chosen on, because a turn that took the same head, a push that replaced it, or a newer look may have come first; the backups fill the slots such a head leaves, and the pending heads are postponed in the same transaction only once it is known which of them are admitted.
            return $this->heads->admitAllForReview($choice, $later);
        } finally {
            $lock->release();
        }
    }
}
