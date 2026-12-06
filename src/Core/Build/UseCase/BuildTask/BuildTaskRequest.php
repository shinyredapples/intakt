<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\BuildTask;

use Intakt\Core\Git\Contract\BranchHead;
use Intakt\Core\Git\Contract\ObjectIdMalformed;

final readonly class BuildTaskRequest
{
    public function __construct(
        public string $project,
        public int $issue,
        public string $remote,
        public string $branch,
        public string $directory,
        public string $image,
        // Only in a rework: the sent-back head its decision accepted, which the clone must hold, because feedback on that head must not be applied to a later one.
        public ?string $head = null,
    ) {
    }

    // The branch alone for a first build, which starts wherever the branch is; with the head in a rework, so the clone holds exactly it.
    /**
     * @throws ObjectIdMalformed
     */
    public function cloned(): string|BranchHead
    {
        return null === $this->head ? $this->branch : new BranchHead($this->branch, $this->head);
    }
}
