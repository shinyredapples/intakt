<?php

declare(strict_types=1);

namespace Intakt\Core\Merge\UseCase\Land;

use DateTimeImmutable;
use Intakt\Core\Build\Contract\IssueOfChange;
use Intakt\Core\Git\Contract\BranchMerge;
use Intakt\Core\Merge\Domain\LandingRefusal;
use Intakt\Core\Merge\Infrastructure\LandingSlots;
use Intakt\Plugin\Forge\Contract\BranchChangeState;
use Intakt\Plugin\Forge\Contract\BranchTip;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ChangeNotFound;
use Intakt\Plugin\Forge\Contract\CiRunState;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\HeadChecks;
use Intakt\Plugin\Forge\Contract\LandingPullRequest;
use Intakt\Plugin\Forge\Contract\LandingReads;

// The re-reads right before a merge (docs/design/05-architecture/08-merge.md, steps 1 and 2): a head that fails one is no longer ready, and an answer that cannot be read fails it too.
final readonly class LandingReadiness
{
    // A person drives the item, so nothing of Intakt's may merge it (docs/design/05-architecture/04-labels.md).
    private const string HANDS_OFF = 'hands-off';

    public function __construct(
        private LandingReads $forge,
        private IssueOfChange $issues,
        private HeadChecks $checks,
        private LandingSlots $slots,
        private SentBackWork $sentBackWork,
        private NewerJudgment $newerJudgment,
        private DependencyDecisionOpen $dependencyDecision,
    ) {
    }

    // CI is read before the task and the pull request so an edit made during the slow CI read is still seen, and main is read first and last so a push to main meanwhile rejects the head (test_fixpass_git.py); a rate limit is no answer about the head, so it reaches the caller.
    /**
     * @throws ForgeRateLimited
     * @throws OwnerAnswersNotRecorded
     */
    public function mergeOf(Land $land, DateTimeImmutable $readyAt): BranchMerge|LandingRefusal
    {
        try {
            $main = $this->forge->mainOf($land->project);

            return $this->ciRefusal($land)
                ?? $this->taskRefusal($land, $readyAt)
                ?? $this->pullRequestMerge($land, $readyAt, $main);
        } catch (ChangeNotFound|ForgeReadFailed) {
            return LandingRefusal::Unreadable;
        }
    }

    // For a head that already holds main, right before its push: git's fetches and the protected-path check take long enough for a person to take the item over, so everything but CI is read once more.
    /**
     * @throws ForgeRateLimited
     * @throws OwnerAnswersNotRecorded
     */
    public function landingOf(Land $land, DateTimeImmutable $readyAt, BranchMerge $checked): BranchMerge|LandingRefusal
    {
        try {
            return $this->taskRefusal($land, $readyAt)
                ?? $this->pullRequestMerge($land, $readyAt, new BranchTip($checked->mainBranch, new CommitId($checked->main)));
        } catch (ChangeNotFound|ForgeReadFailed) {
            return LandingRefusal::Unreadable;
        }
    }

    // For a head whose clean merge of main is recorded: the pull request shows the approved head before the push and the merged one after it, so both are the head's own, and any other commit replaced it. A failed read reaches the caller, because it says nothing about a merge that may already be published.
    /**
     * @throws ForgeRateLimited
     * @throws ForgeReadFailed
     * @throws OwnerAnswersNotRecorded
     */
    public function shownOfTheMerge(Land $land, DateTimeImmutable $readyAt, string $merged): BranchMerge|LandingRefusal
    {
        try {
            return $this->taskRefusal($land, $readyAt) ?? $this->shownHead($land, $readyAt, $merged);
        } catch (ChangeNotFound) {
            return LandingRefusal::Unreadable;
        }
    }

    // Green on exactly this head, never a settled or earlier green result, because a rerun that failed or still runs decides for the head now.
    private function ciRefusal(Land $land): ?LandingRefusal
    {
        $ci = $this->checks->ciStateOf($land->project, new CommitId($land->head));

        return $ci->head->hash === $land->head && CiRunState::Succeeded === $ci->decidingState() ? null : LandingRefusal::CiNotGreen;
    }

    // Only the task Intakt's own build record names, because a pull request's text is untrusted; a pull request no build opened has no task to read.
    private function taskRefusal(Land $land, DateTimeImmutable $readyAt): ?LandingRefusal
    {
        $number = $this->issues->issueOf($land->project, new ChangeId($land->change));
        if (null === $number) {
            return null;
        }

        $task = $this->forge->taskOf($land->project, $number);

        return match (true) {
            !$task->open => LandingRefusal::TaskClosed,
            $task->labels->contains(self::HANDS_OFF) => LandingRefusal::TaskHandsOff,
            $task->updatedAt > $readyAt => LandingRefusal::TaskEdited,
            default => null,
        };
    }

    // The send-back and the newer judgment are asked before the edit, because the owner's comment and the later verdict also count as edits and would hide why the head was refused. The merge names the branch and both commits exactly as read, because the merge of main refuses a remote that holds anything else.
    private function pullRequestMerge(Land $land, DateTimeImmutable $readyAt, BranchTip $main): BranchMerge|LandingRefusal
    {
        $pull = $this->forge->pullRequestOf($land->project, new ChangeId($land->change));
        $refusal = $this->pullRequestRefusal($pull, $main->name, $land->head);
        $branch = $pull->branch;

        return match (true) {
            $refusal instanceof LandingRefusal => $refusal,
            $this->sentBackWork->isIn($land, $land->head) => LandingRefusal::OwnerSentBack,
            $this->newerJudgment->withdraws($land) => LandingRefusal::ReviewChanged,
            // Before the edit too, because Intakt's question counts as one.
            $this->dependencyDecision->holds($land, $pull->updatedAt) => LandingRefusal::DependencyChange,
            $pull->updatedAt > $readyAt => LandingRefusal::PullRequestEdited,
            null === $branch => LandingRefusal::BranchUnavailable,
            default => $this->mainRefusal($land, $main) ?? new BranchMerge($land->project, $branch, $land->head, $main->name, $main->head->hash),
        };
    }

    // Only a pull request Intakt opened lands by the move of main; any other one waits for the forge's merge call, so its branch gets no push either (docs/design/05-architecture/08-merge.md, merging others' pull requests).
    private function pullRequestRefusal(LandingPullRequest $pull, string $mainBranch, string ...$heads): ?LandingRefusal
    {
        return match (true) {
            !$pull->openedByIntakt => LandingRefusal::NotOpenedByIntakt,
            BranchChangeState::Open !== $pull->state => LandingRefusal::PullRequestNotOpen,
            $pull->isDraft => LandingRefusal::PullRequestDraft,
            $pull->labels->contains(self::HANDS_OFF) => LandingRefusal::PullRequestHandsOff,
            !in_array($pull->head->hash, $heads, true) => LandingRefusal::HeadMoved,
            $pull->base !== $mainBranch => LandingRefusal::BaseNotMain,
            default => null,
        };
    }

    private function mainRefusal(Land $land, BranchTip $before): ?LandingRefusal
    {
        $after = $this->forge->mainOf($land->project);

        return $after->name === $before->name && $after->head->hash === $before->head->hash ? null : LandingRefusal::MainMoved;
    }

    private function shownHead(Land $land, DateTimeImmutable $readyAt, string $merged): BranchMerge|LandingRefusal
    {
        $main = $this->forge->mainOf($land->project);
        $pull = $this->forge->pullRequestOf($land->project, new ChangeId($land->change));
        $refusal = $this->pullRequestRefusal($pull, $main->name, $land->head, $merged);
        $branch = $pull->branch;

        return match (true) {
            $refusal instanceof LandingRefusal => $refusal,
            $this->sentBackWork->isIn($land, $merged) => LandingRefusal::OwnerSentBack,
            $this->newerJudgment->withdraws($land) => LandingRefusal::ReviewChanged,
            $this->dependencyDecision->holds($land, $pull->updatedAt) => LandingRefusal::DependencyChange,
            $this->isEdited($land, $readyAt, $pull) => LandingRefusal::PullRequestEdited,
            null === $branch => LandingRefusal::BranchUnavailable,
            default => new BranchMerge($land->project, $branch, $pull->head->hash, $main->name, $main->head->hash),
        };
    }

    // The push of the merge updates the pull request too, so once the merge was shown, only a time later than the first one shown with it counts, whatever that first one is, because the forge's clock can run behind the one that stamped the hand-off. Either time can miss an edit, so the content must also still be the one first read before the push.
    private function isEdited(Land $land, DateTimeImmutable $readyAt, LandingPullRequest $pull): bool
    {
        $holder = $this->slots->holderOf($land->project);
        if ($holder?->turn !== $land->turn) {
            return $pull->updatedAt > $readyAt;
        }

        $showsTheMerge = $pull->head->hash === $holder->mergeOfThisTurn();
        if ($pull->content !== $holder->contentBeforePush && ($showsTheMerge || null !== $holder->contentBeforePush)) {
            return true;
        }

        if ($holder->mergeShownAt instanceof DateTimeImmutable) {
            return $pull->updatedAt > $holder->mergeShownAt;
        }

        if ($showsTheMerge) {
            $this->slots->keepMergeShownAt($land->project, $land->turn, $pull->updatedAt);

            return false;
        }

        return $this->isEditedBeforeThePush($land, $readyAt, $pull);
    }

    // Stored before the push, because the worker can die right after it and the next delivery then has nothing else to compare with.
    private function isEditedBeforeThePush(Land $land, DateTimeImmutable $readyAt, LandingPullRequest $pull): bool
    {
        if ($pull->updatedAt > $readyAt) {
            return true;
        }

        $this->slots->keepContentBeforePush($land->project, $land->turn, $pull->content);

        return false;
    }
}
