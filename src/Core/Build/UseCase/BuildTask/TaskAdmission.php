<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\BuildTask;

use Intakt\Core\Build\Contract\SplitUmbrellas;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\GitHubForge\Contract\IssueReads;
use Intakt\Plugin\GitHubForge\Contract\ListedIssue;

// The failure's text when the named task may not be built, because the caller names the issue and no other issue may stand in for it.
final readonly class TaskAdmission
{
    public function __construct(
        private IssueReads $issues,
        private SplitUmbrellas $umbrellas,
        private OpenPullRequestOfTask $pullRequests,
    ) {
    }

    public function taskOf(BuildTaskRequest $request): ListedIssue|string
    {
        $task = $this->reworkedTaskOf($request);

        return $task instanceof ListedIssue ? $this->withoutOpenPullRequest($request, $task) : $task;
    }

    // The task the rework was assembled with, never the issue read again, so the brief and the check use the text the input was assembled and shown with; the read still refuses a task that is closed or split since.
    public function reworkOf(BuildTaskRequest $request, ListedIssue $task): ListedIssue|string
    {
        $read = $this->reworkedTaskOf($request);

        return $read instanceof ListedIssue ? $task : $read;
    }

    // Without the open pull request check, because a rework builds the task again for exactly its open pull request.
    private function reworkedTaskOf(BuildTaskRequest $request): ListedIssue|string
    {
        try {
            $issue = $this->issues->readOpen($request->project, $request->issue);
        } catch (ForgeReadFailed|ForgeRateLimited $failure) {
            return $failure->getMessage();
        }

        if (!$issue instanceof ListedIssue) {
            return sprintf('project "%s" has no open issue %d', $request->project, $request->issue);
        }

        // Checked at admission as well as at intake, because an operator can name any open issue and the umbrella is never built: docs/design/05-architecture/03-choosing-work.md
        if ($this->umbrellas->of($request->project)->contains($request->issue)) {
            return sprintf('issue %d of project "%s" is split into parts, which are built in its place', $request->issue, $request->project);
        }

        return $issue;
    }

    // One run builds one task, so an issue whose pull request of this install is still open is not built again while that pull request waits for its review.
    private function withoutOpenPullRequest(BuildTaskRequest $request, ListedIssue $issue): ListedIssue|string
    {
        try {
            $open = $this->pullRequests->of($request);
        } catch (ForgeReadFailed|ForgeRateLimited $failure) {
            return $failure->getMessage();
        }

        return $open instanceof ChangeId
            ? sprintf('issue %d of project "%s" already has an open pull request of this install: %s', $request->issue, $request->project, $open->value)
            : $issue;
    }
}
