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
use Intakt\Plugin\Forge\Contract\CiState;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\HeadChecks;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Lock\LockFactory;

final readonly class AdmitToReviewLane
{
    private const string LOOK_AGAIN_AFTER = '+60 seconds';

    public function __construct(
        private ReviewLaneHeads $heads,
        private HeadChecks $checks,
        private ReviewAdmission $admission,
        private LockFactory $locks,
        private ClockInterface $clock,
        // The build slots, because review capacity follows build capacity (docs/design/05-architecture/07-reviews.md).
        #[Autowire(param: BuildServices::SLOTS)]
        private int $slots,
    ) {
    }

    // The pending heads go back before the lane lock is asked for, so a wait for CI holds neither the lock nor a slot (docs/design/05-architecture/08-merge.md#waiting-for-ci).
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

    // A head whose read failed, or whose CI never started, is looked at again later without starting its wait, because such a read says nothing about a running pipeline.
    /**
     * @return list<ReadHead>
     */
    private function readDueHeads(DateTimeImmutable $now): array
    {
        $read = [];
        foreach ($this->heads->dueAt($now) as $head) {
            $readHead = $this->readCiOf($head, $now);
            if (!$readHead instanceof ReadHead) {
                $this->heads->lookAgain($head, null, $now->modify(self::LOOK_AGAIN_AFTER));

                continue;
            }

            $read[] = $readHead;
        }

        return $read;
    }

    // A head with no run and no wait yet is left to the missed-start path (#4426, part 2), so it is never admitted by age; one whose runs vanished while it waited keeps its age.
    private function readCiOf(ReviewLaneHead $head, DateTimeImmutable $now): ?ReadHead
    {
        $ci = $this->ciOf($head);

        return match (true) {
            !$ci instanceof CiState, $ci->isEmpty() && !$head->pendingSince instanceof DateTimeImmutable => null,
            $ci->hasFinished() => ReadHead::finished($head),
            default => ReadHead::pending($head, $now),
        };
    }

    private function ciOf(ReviewLaneHead $head): ?CiState
    {
        try {
            $ci = $this->checks->ciStateOf($head->project, new CommitId($head->head));
        } catch (ForgeReadFailed) {
            return null;
        }

        // An answer for another head says nothing about this one, so it counts as a failed read.
        return $ci->head->hash === $head->head ? $ci : null;
    }

    /**
     * @param list<ReadHead> $read
     */
    private function giveBackThePendingHeads(array $read, DateTimeImmutable $now): void
    {
        foreach ($read as $head) {
            if (!$head->hasFinishedCi()) {
                $this->heads->lookAgain($head->head, $head->pendingSince, $this->lookAgainAt($head, $now));
            }
        }
    }

    // A head the lane may admit by age stays due, so a busy lane lock or a slot a finished head took first never postpones it.
    private function lookAgainAt(ReadHead $head, DateTimeImmutable $now): ?DateTimeImmutable
    {
        return $this->admission->admitsByAge($head, $now) ? null : $now->modify(self::LOOK_AGAIN_AFTER);
    }

    // Tried without waiting, because a busy lock means another turn is admitting; the head then stays due for the next turn.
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
