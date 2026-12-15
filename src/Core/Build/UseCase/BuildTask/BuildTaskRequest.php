<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\BuildTask;

use DateTimeImmutable;
use Intakt\Core\Build\Contract\PullRequestHead;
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
        // Only in a rework: the accepted sent-back head the clone must hold, because its feedback must not reach a later head.
        public ?string $head = null,
        // Only from a lane's claim: the update time of the issue revision the claim check vouched for, so admission refuses any other.
        public ?DateTimeImmutable $revision = null,
        // Only in a rework: the pull request and head the decision accepted, never read again later, because a question the run parks belongs to them.
        public ?PullRequestHead $pullRequest = null,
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
