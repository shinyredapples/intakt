<?php

declare(strict_types=1);

namespace Intakt\Core\Build\Contract;

use DateTimeImmutable;
use Intakt\Core\Platform\Contract\CommandMessage;

// Sent by the build lane once a slot's claim of a task without an open pull request committed, so the build runs in a queue worker and never inside the claim's transaction. A claimed rework queues none yet (#4688).
final readonly class BuildClaimedTask implements CommandMessage
{
    // Under the prefix branch cleanup treats as Intakt's own (CleanupPolicy::INTAKT_PREFIX), so a merged build branch may be cleaned up. The lane's claim key is derived from the same name, so a fresh build and a rework of its pull request never hold two slots for one git branch.
    public const string FRESH_BRANCH_PREFIX = 'intakt/issue-';

    public function __construct(
        public string $project,
        public int $issue,
        public int $slot,
        // When the claim committed, so a copy of this message tells its own claim from a later claim of the same task in the same slot.
        public DateTimeImmutable $claimedAt,
    ) {
    }

    public static function freshBranchOf(int $issue): string
    {
        return self::FRESH_BRANCH_PREFIX.$issue;
    }

    // One name for the git branch a build pushes, because the lane derives its claim key from it too.
    public function branch(): string
    {
        return self::freshBranchOf($this->issue);
    }
}
