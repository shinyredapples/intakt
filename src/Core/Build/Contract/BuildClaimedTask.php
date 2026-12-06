<?php

declare(strict_types=1);

namespace Intakt\Core\Build\Contract;

use Intakt\Core\Platform\Contract\CommandMessage;

// Sent by the build lane once a slot's claim of the task committed, so the build runs in a queue worker and never inside the claim's transaction.
final readonly class BuildClaimedTask implements CommandMessage
{
    public function __construct(
        public string $project,
        public int $issue,
        public int $slot,
        // Null for a fresh build, because only a rework has a branch already: the head branch of its open pull request.
        public ?string $pullRequestBranch,
    ) {
    }
}
