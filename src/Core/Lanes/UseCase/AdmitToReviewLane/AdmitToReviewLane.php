<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\AdmitToReviewLane;

use DateTimeImmutable;
use Intakt\Core\Lanes\Contract\AdmittedBy;
use Intakt\Core\Lanes\Contract\AdmittedReviewHead;
use Intakt\Core\Lanes\Contract\ReviewLaneAdmission;
use Intakt\Core\Lanes\Domain\AdmittedHead;
use Intakt\Core\Lanes\Domain\HeadLook;
use Intakt\Core\Lanes\Domain\LookedHead;
use Intakt\Core\Lanes\Domain\ReviewAdmission;
use Intakt\Core\Lanes\Domain\ReviewLaneChoice;
use Intakt\Core\Lanes\Domain\ReviewLaneHead;
use Intakt\Core\Lanes\Infrastructure\ReviewLaneHeads;
use Intakt\Core\Lanes\UseCase\LookAtQueuedHead\LookAtQueuedHead;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\OpenChange;
use LogicException;
use NoDiscard;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\Lock\LockFactory;

// Looks at the due heads before it asks for the lane lock, because a wait for CI holds no lock: see docs/design/05-architecture/08-merge.md. The admitted heads stay queued until ReviewLaneHeads::takeAdmitted() removes each in its round start's transaction, because the watcher defers a start or rolls it back and tries again on a later tick.
#[AsAlias(ReviewLaneAdmission::class)]
final readonly class AdmitToReviewLane implements ReviewLaneAdmission
{
    public const string LANE_LOCK = 'lanes-review-lane';
    // 60 seconds because it is the watcher's interval for reading a pending head again; the design's backing-off re-checks are not built.
    private const int LOOK_AGAIN_AFTER_SECONDS = 60;

    public function __construct(
        private LookAtQueuedHead $look,
        private ReviewLaneHeads $heads,
        private ReviewAdmission $admission,
        private ReviewCycles $cycles,
        private LockFactory $locks,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return list<AdmittedHead>
     */
    #[NoDiscard]
    public function __invoke(int $freeSlots): array
    {
        return $this->admit($this->heads->due($this->clock->now()), $freeSlots);
    }

    public function admitAmong(string $project, array $candidates): array
    {
        $due = $this->dueAmong($project, $candidates);

        return $this->admissionsOf($project, $this->admit($due, count($due)));
    }

    // Only the queued entries that hold exactly a candidate's head, so a head the watcher does not hold under its change lock is never looked at or chosen in its tick.
    /**
     * @param list<OpenChange> $candidates
     *
     * @return list<ReviewLaneHead>
     */
    private function dueAmong(string $project, array $candidates): array
    {
        $holdsACandidate = static fn (ReviewLaneHead $queued): bool => $queued->project === $project
            && array_any($candidates, static fn (OpenChange $open): bool => $open->id->value === $queued->change && $open->head->equals($queued->commitId()));

        return array_values(array_filter($this->heads->due($this->clock->now()), $holdsACandidate));
    }

    /**
     * @param list<AdmittedHead> $admitted
     *
     * @return list<AdmittedReviewHead>
     */
    private function admissionsOf(string $project, array $admitted): array
    {
        return array_map(fn (AdmittedHead $head): AdmittedReviewHead => $this->admissionOf($project, $head), $admitted);
    }

    private function admissionOf(string $project, AdmittedHead $admitted): AdmittedReviewHead
    {
        $take = fn (): bool => $this->heads->takeAdmitted($admitted);

        return new AdmittedReviewHead($project, new ChangeId($admitted->head->change), $admitted->head->commitId(), HeadLook::Pending === $admitted->look ? AdmittedBy::Age : AdmittedBy::FinishedCi, $take);
    }

    /**
     * @param list<ReviewLaneHead> $due
     *
     * @return list<AdmittedHead>
     */
    private function admit(array $due, int $freeSlots): array
    {
        $looked = $this->lookAt($due);
        $now = $this->clock->now();
        $chosen = $this->lookOf($this->admission->take($looked, $now, $freeSlots), $looked);
        $rest = $this->without($looked, $chosen);
        $backups = $this->lookOf($this->admission->take($rest, $now, count($rest)), $looked);

        return $this->chooseUnderTheLaneLock(new ReviewLaneChoice($chosen, $backups, $this->pendingOf($rest)), $now->modify(sprintf('+%d seconds', self::LOOK_AGAIN_AFTER_SECONDS)));
    }

    /**
     * @param list<ReviewLaneHead> $due
     *
     * @return list<LookedHead>
     */
    private function lookAt(array $due): array
    {
        return array_map(
            fn (ReviewLaneHead $queued): LookedHead => new LookedHead($queued, ($this->look)($queued)),
            $due,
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
     * @return list<AdmittedHead>
     */
    private function chooseUnderTheLaneLock(ReviewLaneChoice $choice, DateTimeImmutable $later): array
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
            // Checked again by id and by the CI each was chosen on, because a push that replaced it, a hand-over or a newer look may have come first; the backups fill the slots such a head leaves, and only the pending heads not chosen are postponed. The chosen heads stay queued, so a round start that is deferred or fails before it commits leaves them due for the next turn. A head whose review cycles ran out is handed over first and leaves its slot to the next candidate.
            return $this->cycles->chooseWithCyclesLeft($choice, $this->clock->now(), $later);
        } finally {
            $lock->release();
        }
    }
}
