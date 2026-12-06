<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubWorkSource;

use Closure;
use DateTimeImmutable;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\GitHubForge\Contract\BranchPullRequest;
use Intakt\Plugin\GitHubForge\Contract\ListedIssue;
use Intakt\Plugin\GitHubForge\Contract\PullRequestBranches;

// Lists every pull request the issue listing was last scripted with, on a branch that names no task unless a test scripts one, and counts every read, because a test must see that the branches are read on each call.
final class RecordedPullRequestBranches implements PullRequestBranches
{
    public int $reads = 0;
    /** @var array<int, string> */
    public array $branchOf = [];
    /** @var list<int> */
    public array $leftOut = [];
    /** @var array<int, DateTimeImmutable> */
    public array $updatedAtOf = [];
    // The body a pull request has when the branches are read, when a test edits it after the issue listing; the listed body otherwise.
    /** @var array<int, string> */
    public array $bodyOf = [];
    /** @var list<int> */
    public array $drafts = [];
    public ?ForgeReadFailed $failure = null;
    public ?Closure $during = null;

    public function __construct(
        private readonly RecordedIssueReads $issues,
    ) {
    }

    public function openOf(string $project): array
    {
        ++$this->reads;
        if ($this->during instanceof Closure) {
            ($this->during)();
        }

        if ($this->failure instanceof ForgeReadFailed) {
            throw $this->failure;
        }

        return $this->listed();
    }

    // Without counting or failing, because a double that stands in for another read of the forge must not change what a test counts.
    /**
     * @return list<BranchPullRequest>
     */
    public function listed(): array
    {
        $pulls = array_filter($this->issues->lastListed, fn (ListedIssue $issue): bool => $issue->isPullRequest && !in_array($issue->number, $this->leftOut, true));
        ksort($pulls);

        return array_values(array_map(fn (ListedIssue $pull): BranchPullRequest => new BranchPullRequest($pull->number, $this->branchOf[$pull->number] ?? 'chore/tidy-up', $pull->author, $this->updatedAtOf[$pull->number] ?? $pull->updatedAt, $this->bodyOf[$pull->number] ?? $pull->body, 'https://github.com/acme/app/pull/'.$pull->number, new CommitId(str_repeat('a', 40)), in_array($pull->number, $this->drafts, true)), $pulls));
    }
}
