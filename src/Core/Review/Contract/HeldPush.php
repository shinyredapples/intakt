<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

// Named by the task's issue and the exact commit, because a held change has no pull request yet and its approval never carries to another commit.
final readonly class HeldPush
{
    public function __construct(
        public string $project,
        public int $issue,
        public string $commit,
    ) {
    }
}
