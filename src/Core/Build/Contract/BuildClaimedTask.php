<?php

declare(strict_types=1);

namespace Intakt\Core\Build\Contract;

use Intakt\Core\Platform\Contract\CommandMessage;

// Sent by the build lane once a slot's claim of the task committed, so the build runs in a queue worker and never inside the claim's transaction.
final readonly class BuildClaimedTask implements CommandMessage
{
    // Under the prefix branch cleanup treats as Intakt's own (CleanupPolicy::INTAKT_PREFIX), so a merged build branch may be cleaned up. The lane's claim key is derived from the same name, so a fresh build and a rework of its pull request never hold two slots for one git branch.
    public const string FRESH_BRANCH_PREFIX = 'intakt/issue-';

    public function __construct(
        public string $project,
        public int $issue,
        public int $slot,
        // Null for a fresh build, because only a rework has a branch already: the head branch of its open pull request.
        public ?string $pullRequestBranch,
    ) {
    }

    public static function freshBranchOf(int $issue): string
    {
        return self::FRESH_BRANCH_PREFIX.$issue;
    }

    // The git branch the build pushes: the pull request's for a rework, else the one a fresh build of the issue opens.
    public function branch(): string
    {
        return $this->pullRequestBranch ?? self::freshBranchOf($this->issue);
    }
}
