<?php

declare(strict_types=1);

namespace Intakt\Core\Git\Contract;

// The commits the landing re-read on the forge, because the merge is made of exactly these and refused when the remote holds anything else.
final readonly class BranchMerge
{
    public function __construct(
        public string $project,
        public string $branch,
        public string $head,
        public string $mainBranch,
        public string $main,
    ) {
    }
}
