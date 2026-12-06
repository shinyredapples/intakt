<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\AdmitToReviewLane;

use DateTimeImmutable;
use Intakt\Core\Build\Contract\BuildServices;
use Intakt\Core\Lanes\Contract\LanesServices;
use Intakt\Core\Lanes\Domain\ReadHead;
use Intakt\Core\Lanes\Domain\ReviewAdmission;
use Intakt\Core\Lanes\Domain\ReviewLaneHead;
use Intakt\Core\Lanes\Infrastructure\ReviewLaneHeads;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\HeadChecks;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Lock\LockFactory;

// One turn of the review lane: every due head's CI is read, the pending ones go back to the queue, and one head is taken into a free review slot (docs/design/05-architecture/08-merge.md#waiting-for-ci).
final readonly class AdmitToReviewLane
{
    private const string LOOK_AGAIN_AFTER = '+60 seconds';

    public function __construct(
        private ReviewLaneHeads $heads,
        private HeadChecks $checks,
        private ReviewAdmission $admission,
        private LockFactory $locks,
        private ClockInterface $clock,
        // Review capacity follows build capacity (docs/design/05-architecture/07-reviews.md).
        #[Autowire(param: BuildServices::SLOTS)]
        private int $slots,
    ) {
    }

    // The pending heads go back before the lane lock is asked for, so a wait for CI holds neither the lock nor a slot.
    public function __invoke(): ?ReviewLaneHead
    {
        $now = $this->clock->now();
        if (!$this->hasAFreeSlot()) {
            return null;
        }

        $read = $this->readDueHeads($now);
        $this->giveBackThePendingHeads($read, $now);
        $next = $this->admission->next($read, $now);

        return $next instanceof ReadHead ? $this->takenUnderTheLaneLock($next->head, $now) : null;
    }

    private function hasAFreeSlot(): bool
    {
        return $this->heads->inReview() < $this->slots;
    }

    // A head whose read failed is looked at again later and keeps its pending moment, because the read said nothing about its CI.
    /**
     * @return list<ReadHead>
     */
    private function readDueHeads(DateTimeImmutable $now): array
    {
        $read = [];
        foreach ($this->heads->dueAt($now) as $head) {
            $finished = $this->ciHasFinished($head);
            if (null === $finished) {
                $this->heads->lookAgain($head, $head->pendingSince, $now->modify(self::LOOK_AGAIN_AFTER));

                continue;
            }

            $read[] = $finished ? ReadHead::finished($head) : ReadHead::pending($head, $now);
        }

        return $read;
    }

    private function ciHasFinished(ReviewLaneHead $head): ?bool
    {
        try {
            $ci = $this->checks->ciStateOf($head->project, new CommitId($head->head));
        } catch (ForgeReadFailed) {
            return null;
        }

        // An answer for another head says nothing about this one, so it counts as a failed read.
        return $ci->head->hash === $head->head ? $ci->hasFinished() : null;
    }

    // Also the head about to be admitted by age, so it keeps its pending moment when the lane lock is busy or the slots fill first.
    /**
     * @param list<ReadHead> $read
     */
    private function giveBackThePendingHeads(array $read, DateTimeImmutable $now): void
    {
        foreach ($read as $head) {
            if (!$head->hasFinishedCi()) {
                $this->heads->lookAgain($head->head, $head->pendingSince, $now->modify(self::LOOK_AGAIN_AFTER));
            }
        }
    }

    // Tried without waiting: a busy lock means another turn is admitting, and the head stays due for the next turn.
    private function takenUnderTheLaneLock(ReviewLaneHead $head, DateTimeImmutable $now): ?ReviewLaneHead
    {
        $lock = $this->locks->createLock(LanesServices::REVIEW_LANE_LOCK);
        if (!$lock->acquire()) {
            return null;
        }

        try {
            return $this->hasAFreeSlot() && $this->heads->takeIntoReview($head, $now) ? $head : null;
        } finally {
            $lock->release();
        }
    }
}
