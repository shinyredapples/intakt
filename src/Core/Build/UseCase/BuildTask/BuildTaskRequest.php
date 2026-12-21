<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\BuildTask;

use DateTimeImmutable;
use Intakt\Core\Build\Contract\PullRequestHead;
use Intakt\Core\Git\Contract\BranchHead;
use Intakt\Core\Git\Contract\ObjectIdMalformed;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class BuildTaskRequest
{
    public function __construct(
        public string $project,
        public int $issue,
        public string $remote,
        public string $branch,
        public string $directory,
        public string $image,
        // Only in a rework: the pull request and sent-back head the decision accepted, never read again later; the one source of the head, because the clone must hold it and a question the run parks belongs to it.
        public ?PullRequestHead $pullRequest = null,
        // Only from a lane's claim: the update time of the issue revision the claim check vouched for, so admission refuses any other.
        public ?DateTimeImmutable $revision = null,
        // Only in a rework a move of main released from its hold, because only that run is asked to merge main, and both hand-back checks must allow exactly that merge.
        public bool $mergeMain = false,
        // Only in the merge of main a held head takes once its blocker merged: the blocker's merge commit, so a pushed head without the fix is refused.
        public ?string $mustContain = null,
    ) {
    }

    public function acceptedHead(): ?string
    {
        return $this->pullRequest?->head->hash;
    }

    // The branch alone for a first build, which starts wherever the branch is; with the head in a rework, so the clone holds exactly it.
    /**
     * @throws ObjectIdMalformed
     */
    public function cloned(): string|BranchHead
    {
        $head = $this->acceptedHead();

        return null === $head ? $this->branch : new BranchHead($this->branch, $head);
    }
}
