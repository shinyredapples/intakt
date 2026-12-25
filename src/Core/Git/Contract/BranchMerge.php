<?php

declare(strict_types=1);

namespace Intakt\Core\Git\Contract;

// The commits the landing re-read on the forge, because the merge of main into the branch, and then the move of main to the branch's head, are made of exactly these and refused when the remote's branch or main is seen at another commit before the push.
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
