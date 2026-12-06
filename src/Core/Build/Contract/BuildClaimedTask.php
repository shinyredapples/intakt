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
        // The head branch of the task's open pull request; null for a fresh build, whose branch the build names.
        public ?string $pullRequestBranch,
    ) {
    }
}
