<?php

declare(strict_types=1);

namespace Intakt\Core\Merge\UseCase\Land;

use DateTimeImmutable;
use Intakt\Core\Git\Contract\BranchMerge;
use Intakt\Core\Git\Contract\PreparedMerge;
use Intakt\Core\Git\Contract\ProtectedHeads;
use Intakt\Core\Merge\Contract\LandingRelease;
use Intakt\Core\Merge\Domain\LandingRefusal;
use Intakt\Core\Merge\Infrastructure\LandingSlots;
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
        private ProtectedHeads $protected,
        private LandingSlots $slots,
        private TurnPush $pushes,
    ) {
    }

    // The landing once the merged head may move main, and null while it waits for an answer; a failed read is no answer about it either, so the published merge keeps its turn until the wait ceiling.
    /**
     * @throws ForgeRateLimited
     * @throws LandingTurnEnded
     * @throws OwnerAnswersNotRecorded
     */
    public function outcomeOf(Land $land, DateTimeImmutable $readyAt, string $merged): BranchMerge|LandingRelease|LandingRefusal|null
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
        $shown = $this->shownDuringTheTurn($land, $readyAt, $merged);
        if ($shown instanceof LandingRefusal) {
            return $shown;
        }

        // Never twice, because the approved head shown after the merge is an old answer or a branch somebody put back.
        if ($shown->head === $merged || $this->slots->holderOf($land->project)?->mergeShownAt instanceof DateTimeImmutable) {
            return null;
        }

        try {
            $this->pushes->during($land, fn () => $this->branches->publishMerge(new PreparedMerge($land->project, $shown->branch, $land->head, $merged)));
        } catch (ForgeWriteFailed) {
            return $this->failedPushRefusal($land, $readyAt, $merged);
        }

        // Read at once, because the update time first seen with the merge is the one every later edit is told from.
        $published = $this->shownDuringTheTurn($land, $readyAt, $merged);

        return $published instanceof LandingRefusal ? $published : null;
    }

    // The turn is checked after the reads, because they are slow and a job whose turn ended must neither push to the branch nor read CI.
    /**
     * @throws LandingTurnEnded
     */
    private function shownDuringTheTurn(Land $land, DateTimeImmutable $readyAt, string $merged): BranchMerge|LandingRefusal
    {
        $shown = $this->readiness->shownOfTheMerge($land, $readyAt, $merged);
        if ($this->slots->holderOf($land->project)?->turn !== $land->turn) {
            throw LandingTurnEnded::of($land->project);
        }

        return $shown;
    }

    // Read again, because a push whose answer was lost may still have reached the branch.
    /**
     * @throws LandingTurnEnded
     */
    private function failedPushRefusal(Land $land, DateTimeImmutable $readyAt, string $merged): ?LandingRefusal
    {
        $shown = $this->shownDuringTheTurn($land, $readyAt, $merged);

        return match (true) {
            $shown instanceof LandingRefusal => $shown,
            $shown->head === $merged => null,
            default => LandingRefusal::MergeNotPublished,
        };
    }

    // Only CI of exactly the merged commit counts. A cancelled run did not fail but will not finish either, so the head gives way without being called failed.
    private function ciOutcome(Land $land, DateTimeImmutable $readyAt, string $merged): BranchMerge|LandingRelease|LandingRefusal|null
    {
        $ci = $this->checks->ciStateOf($land->project, new CommitId($merged));

        return match ($ci->head->hash === $merged ? $ci->decidingState() : null) {
            CiRunState::Succeeded => $this->greenOutcome($land, $readyAt, $merged),
            CiRunState::Failed => LandingRelease::MergedHeadCiFailed,
            CiRunState::Cancelled => LandingRefusal::CiNotGreen,
            CiRunState::Queued, CiRunState::Unfinished, null => null,
        };
    }

    // The protected paths once more, because the owner can protect a path while the merge waits for CI. The forge is read again after that check, because git takes long enough for a person to take the item over.
    private function greenOutcome(Land $land, DateTimeImmutable $readyAt, string $merged): BranchMerge|LandingRefusal|null
    {
        $landing = $this->landingOfTheMerge($land, $readyAt, $merged);
        if (!$landing instanceof BranchMerge) {
            return $landing;
        }

        return $this->protected->ofLanding($landing)->touchesProtectedPaths() ? LandingRefusal::ProtectedPaths : $this->landingOfTheMerge($land, $readyAt, $merged);
    }

    // The task and the pull request once more, because a person may have taken over or pushed while CI was read. CI tested the merge of one main commit, so a main that left it needs a new merge; a merge recorded without that commit, by the release before, counts as left.
    private function landingOfTheMerge(Land $land, DateTimeImmutable $readyAt, string $merged): BranchMerge|LandingRefusal|null
    {
        $shown = $this->readiness->shownOfTheMerge($land, $readyAt, $merged);

        return match (true) {
            $shown instanceof LandingRefusal => $shown,
            $shown->head !== $merged => null,
            $shown->main !== $this->slots->holderOf($land->project)?->mainOfThisTurnsMerge() => LandingRefusal::MainMoved,
            default => $shown,
        };
    }
}
