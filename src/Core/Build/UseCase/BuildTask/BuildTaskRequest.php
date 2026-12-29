<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\BuildTask;

use DateTimeImmutable;
use Intakt\Core\Build\Contract\PullRequestHead;
use Intakt\Core\Git\Contract\BranchHead;
use Intakt\Core\Git\Contract\ObjectIdMalformed;
use Intakt\Core\Git\Contract\PushedHeadClaim;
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
        // Only in a rework whose decision asked for a merge of main (Contract\MergeMainCause), because both hand-back checks must allow exactly that merge.
        public bool $mergeMain = false,
        // The merged blocker's merge commit, so a merge of main that lacks the fix is refused.
        public ?string $mustContain = null,
        // Only for the push of a session a limit stopped, because its commits must reach the branch also when main conflicts with them.
        public bool $unfinished = false,
        // In a rework, so no second rework starts on a head this run pushes while it goes on, and for the push of a stopped session, so a push nobody confirmed still names its head.
        public ?PushedHeadClaim $headClaim = null,
    ) {
    }

    public function acceptedHead(): ?string
    {
        return $this->pullRequest?->head->hash;
    }

    // Without the commit it must contain, because only the finished head must hold the merge the rework was asked for.
    public function ofUnfinishedWork(PushedHeadClaim $claim): self
    {
        return clone($this, ['mustContain' => null, 'unfinished' => true, 'headClaim' => $claim]);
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
