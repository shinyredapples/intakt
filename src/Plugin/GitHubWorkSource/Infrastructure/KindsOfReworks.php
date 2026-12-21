<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubWorkSource\Infrastructure;

use Intakt\Core\Build\Contract\BlockerMerges;
use Intakt\Core\Build\Contract\SentBackHeads;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Plugin\GitHubForge\Contract\BaseConflicts;
use Intakt\Plugin\GitHubForge\Contract\BranchPullRequest;
use Intakt\Plugin\GitHubWorkSource\Domain\OpenPullRequestWork;

// Read for the tasks that have an open pull request only, on the head the branch listing showed, and never kept, because a push, a review or a move of main changes the answer between two ticks. No open-pull-request listing of its own, because that is the watcher's routine listing, which the budget reserve paces.
final readonly class KindsOfReworks
{
    public function __construct(
        private SentBackHeads $sentBack,
        private BaseConflicts $conflicts,
        private BlockerMerges $blockerMerges,
    ) {
    }

    // A sent-back head is not asked whether it conflicts, because its rework goes first either way; a held head whose blocker merged owes a merge of main first, because its old runs are red and would rank it as sent back.
    /**
     * @param array<int, BranchPullRequest> $reworks
     *
     * @return array<int, OpenPullRequestWork>
     *
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     */
    public function of(string $project, array $reworks): array
    {
        return array_map(fn (BranchPullRequest $pull): OpenPullRequestWork => match (true) {
            $this->blockerMerges->isOutstanding($project, new OpenChange(new ChangeId($pull->url), $pull->head, $pull->updatedAt)) => OpenPullRequestWork::MergeOfMain,
            $this->sentBack->isSentBack($project, new OpenChange(new ChangeId($pull->url), $pull->head, $pull->updatedAt)) => OpenPullRequestWork::SentBackRework,
            $this->conflicts->conflictsWithBase($project, $pull) => OpenPullRequestWork::MergeOfMain,
            default => OpenPullRequestWork::Other,
        }, $reworks);
    }
}
