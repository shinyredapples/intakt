<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\AdmitToReviewLane;

use Closure;
use DateTimeImmutable;
use Intakt\Core\Lanes\Contract\AdmittedReviewHead;
use Intakt\Core\Lanes\Contract\ReviewLaneAdmission;
use Intakt\Core\Lanes\Domain\AdmittedHead;
use Intakt\Core\Lanes\Domain\AdmittedHeadMustComeFromTheLane;
use Intakt\Core\Lanes\Domain\HeadLook;
use Intakt\Core\Lanes\Domain\LookedHead;
use Intakt\Core\Lanes\Domain\PushedHead;
use Intakt\Core\Lanes\Domain\ReviewAdmission;
use Intakt\Core\Lanes\Domain\ReviewLaneChoice;
use Intakt\Core\Lanes\Domain\ReviewLaneHead;
use Intakt\Core\Lanes\Infrastructure\ReviewLaneHeads;
use Intakt\Core\Lanes\UseCase\LookAtQueuedHead\LookAtQueuedHead;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use LogicException;
use NoDiscard;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Lock\LockFactory;
use WeakMap;

// Looks at the due heads before it asks for the lane lock, because a wait for CI holds no lock: see docs/design/05-architecture/08-merge.md. The admitted heads stay queued until takeAdmitted() removes each in its round start's transaction, because a round start may be deferred or rolled back and tried again on a later tick.
final readonly class AdmitToReviewLane implements ReviewLaneAdmission
{
    public const string LANE_LOCK = 'lanes-review-lane';
    // 60 seconds because it is the watcher's interval for reading a pending head again; the design's backing-off re-checks are not built.
    private const int LOOK_AGAIN_AFTER_SECONDS = 60;

    /** @var WeakMap<AdmittedHead, true> */
    private WeakMap $issued;

    public function __construct(
        private LookAtQueuedHead $look,
        private ReviewLaneHeads $heads,
        private ReviewAdmission $admission,
        private ReviewCycles $cycles,
        private LockFactory $locks,
        private ClockInterface $clock,
    ) {
        $this->issued = new WeakMap();
    }

    /**
     * @return list<AdmittedHead>
     */
    #[NoDiscard]
    public function __invoke(int $freeSlots): array
    {
        return $this->admitAmong($this->heads->due($this->clock->now()), $freeSlots);
    }

    /**
     * @param list<ChangeId> $changes
     *
     * @return list<AdmittedHead>
     */
    #[NoDiscard]
    public function admit(string $project, array $changes, int $freeSlots): array
    {
        $admitted = $this->admitAmong($this->heads->dueIn($project, $changes, $this->clock->now()), $freeSlots);

        foreach ($admitted as $head) {
            $this->issued[$head] = true;
        }

        return $admitted;
    }

    #[NoDiscard]
    public function takeAdmitted(AdmittedReviewHead $admitted): bool
    {
        return $this->heads->takeAdmitted($this->issuedAs($admitted));
    }

    /**
     * @param Closure(): void $start
     */
    public function startWithCyclesLeft(AdmittedReviewHead $admitted, Closure $start): void
    {
        $this->cycles->startWithCyclesLeft($this->issuedAs($admitted), $start, $this->clock->now());
    }

    public function startWaitForMain(AdmittedReviewHead $admitted): void
    {
        $waiting = $this->issuedAs($admitted);

        $this->heads->startWaitForMain($waiting->head, $waiting->number);
    }

    public function endWaitForMain(AdmittedReviewHead $admitted): void
    {
        $waited = $this->issuedAs($admitted);

        $this->heads->endWaitForMain($waited->head, $waited->number);
    }

    #[NoDiscard]
    public function handedOver(string $project, ChangeId $change, CommitId $head): bool
    {
        return $this->heads->isHandedOver(new PushedHead($project, $change, $head));
    }

    /**
     * @param list<ReviewLaneHead> $due
     *
     * @return list<AdmittedHead>
     */
    private function admitAmong(array $due, int $freeSlots): array
    {
        $looked = $this->lookAt($due);
        $now = $this->clock->now();
        $chosen = $this->lookOf($this->admission->take($looked, $now, $freeSlots), $looked);
        $rest = $this->without($looked, $chosen);
        $backups = $this->lookOf($this->admission->take($rest, $now, count($rest)), $looked);
        $admitted = $this->chooseUnderTheLaneLock(new ReviewLaneChoice($chosen, $backups, $this->pendingOf($rest)), $now->modify(sprintf('+%d seconds', self::LOOK_AGAIN_AFTER_SECONDS)));
        $this->endWaitsForMain($looked, $admitted);

        return $admitted;
    }

    /**
     * @param list<ReviewLaneHead> $due
     *
     * @return list<LookedHead>
     */
    private function lookAt(array $due): array
    {
        return array_map(
            $this->look->lookedAt(...),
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

    // Of every head this turn looked at and did not admit, because nobody asks main for such a head, so it waits for CI or for a reviewer again; an admitted one is decided by its boot.
    /**
     * @param list<LookedHead>   $looked
     * @param list<AdmittedHead> $admitted
     */
    private function endWaitsForMain(array $looked, array $admitted): void
    {
        $heads = array_map(static fn (AdmittedHead $head): ReviewLaneHead => $head->head, $admitted);

        foreach ($looked as $candidate) {
            if (!in_array($candidate->head, $heads, true)) {
                $this->heads->endWaitForMain($candidate->head, $candidate->number);
            }
        }
    }

    private function issuedAs(AdmittedReviewHead $admitted): AdmittedHead
    {
        if (!$admitted instanceof AdmittedHead || !isset($this->issued[$admitted])) {
            throw AdmittedHeadMustComeFromTheLane::of($admitted);
        }

        return $admitted;
    }
}
