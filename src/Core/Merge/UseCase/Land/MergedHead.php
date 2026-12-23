<?php

declare(strict_types=1);

namespace Intakt\Core\Merge\UseCase\Land;

use DateTimeImmutable;
use Intakt\Core\Git\Contract\PreparedMerge;
use Intakt\Core\Merge\Contract\LandingRelease;
use Intakt\Core\Merge\Domain\LandingRefusal;
use Intakt\Core\Merge\Infrastructure\LandingJobLocks;
use Intakt\Core\Merge\Infrastructure\LandingSlots;
use Intakt\Plugin\Forge\Contract\BranchTip;
use Intakt\Plugin\Forge\Contract\CiRunState;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\Forge\Contract\HeadChecks;
use Intakt\Plugin\Forge\Contract\LandingBranches;

// Safe to ask again on every delivery of the landing job, because the pull request's own head tells whether the merge is already published (docs/design/05-architecture/08-merge.md, CI runs once more on the merged head).
final readonly class MergedHead
{
    public function __construct(
        private LandingReadiness $readiness,
        private LandingBranches $branches,
        private HeadChecks $checks,
        private LandingSlots $slots,
        private LandingJobLocks $locks,
    ) {
    }

    // Null while the merged head waits for an answer; a failed read is no answer about it either, so the published merge keeps its turn until the wait ceiling.
    /**
     * @throws ForgeRateLimited
     * @throws LandingTurnEnded
     */
    public function outcomeOf(Land $land, DateTimeImmutable $readyAt, string $merged): LandingRelease|LandingRefusal|null
    {
        try {
            return $this->publicationRefusal($land, $readyAt, $merged) ?? $this->ciOutcome($land, $readyAt, $merged);
        } catch (ForgeReadFailed) {
            return null;
        }
    }

    /**
     * @throws LandingTurnEnded
     */
    private function publicationRefusal(Land $land, DateTimeImmutable $readyAt, string $merged): ?LandingRefusal
    {
        $branch = $this->branchDuringTheTurn($land, $readyAt, $merged);
        if ($branch instanceof LandingRefusal) {
            return $branch;
        }

        // Never twice, because the approved head shown after the merge is an old answer or a branch somebody put back.
        if ($branch->head->hash === $merged || $this->slots->holderOf($land->project)?->mergeShownAt instanceof DateTimeImmutable) {
            return null;
        }

        try {
            $this->publishDuringTheTurn($land, $branch->name, $merged);
        } catch (ForgeWriteFailed) {
            return $this->failedPushRefusal($land, $readyAt, $merged);
        }

        // Read at once, because the update time first seen with the merge is the one every later edit is told from.
        $shown = $this->branchDuringTheTurn($land, $readyAt, $merged);

        return $shown instanceof LandingRefusal ? $shown : null;
    }

    // The turn is checked after the reads, because they are slow and a job whose turn ended must neither push to the branch nor read CI.
    /**
     * @throws LandingTurnEnded
     */
    private function branchDuringTheTurn(Land $land, DateTimeImmutable $readyAt, string $merged): BranchTip|LandingRefusal
    {
        $branch = $this->readiness->branchOfTheMerge($land, $readyAt, $merged);
        if ($this->slots->holderOf($land->project)?->turn !== $land->turn) {
            throw LandingTurnEnded::of($land->project);
        }

        return $branch;
    }

    // Every release asks for this lock under the slot's row lock, so a turn found there after the lock was taken cannot end before the push did.
    /**
     * @throws ForgeWriteFailed
     * @throws LandingTurnEnded
     */
    private function publishDuringTheTurn(Land $land, string $branch, string $merged): void
    {
        $push = $this->locks->pushLockOf($land->project);
        // Waited for, because a release holds it only for the moment it asks.
        $push->acquire(true);

        try {
            if ($this->slots->inTurnOf($land->project, fn (): ?int => $this->slots->holderOf($land->project)?->turn) !== $land->turn) {
                throw LandingTurnEnded::of($land->project);
            }

            $this->branches->publishMerge(new PreparedMerge($land->project, $branch, $land->head, $merged));
        } finally {
            $push->release();
        }
    }

    // Read again, because a push whose answer was lost may still have reached the branch.
    /**
     * @throws LandingTurnEnded
     */
    private function failedPushRefusal(Land $land, DateTimeImmutable $readyAt, string $merged): ?LandingRefusal
    {
        $branch = $this->branchDuringTheTurn($land, $readyAt, $merged);

        return match (true) {
            $branch instanceof LandingRefusal => $branch,
            $branch->head->hash === $merged => null,
            default => LandingRefusal::MergeNotPublished,
        };
    }

    // Only CI of exactly the merged commit counts. A cancelled run did not fail but will not finish either, so the head gives way without being called failed.
    private function ciOutcome(Land $land, DateTimeImmutable $readyAt, string $merged): LandingRelease|LandingRefusal|null
    {
        $ci = $this->checks->ciStateOf($land->project, new CommitId($merged));

        return match ($ci->head->hash === $merged ? $ci->decidingState() : null) {
            CiRunState::Succeeded => $this->greenOutcome($land, $readyAt, $merged),
            CiRunState::Failed => LandingRelease::MergedHeadCiFailed,
            CiRunState::Cancelled => LandingRefusal::CiNotGreen,
            CiRunState::Queued, CiRunState::Unfinished, null => null,
        };
    }

    // The task and the pull request once more, because a person may have taken over or pushed while CI was read.
    private function greenOutcome(Land $land, DateTimeImmutable $readyAt, string $merged): LandingRelease|LandingRefusal|null
    {
        $branch = $this->readiness->branchOfTheMerge($land, $readyAt, $merged);

        return match (true) {
            $branch instanceof LandingRefusal => $branch,
            $branch->head->hash === $merged => LandingRelease::Merged,
            default => null,
        };
    }
}
