<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\ReworkPullRequest;

use Intakt\Core\Build\Contract\BuildBrief;
use Intakt\Core\Build\Contract\Decisions;
use Intakt\Core\Build\Contract\PullRequestHead;
use Intakt\Core\Build\Contract\Rework;
use Intakt\Core\Build\Contract\TaskKind;
use Intakt\Core\Review\Contract\Labels;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\GitHubForge\Contract\ListedIssue;

// The task, branch, fixes and decided pull request head, because the rework run builds exactly that.
final readonly class ReworkInput
{
    public function __construct(
        public ListedIssue $task,
        public string $branch,
        public Rework $rework,
        public PullRequestHead $sentBack,
        // Only for the merge of main after a blocker merged: the commit the pushed head must contain.
        public ?CommitId $blockerMerge = null,
    ) {
    }

    // Title, blank line, body and the labels' kind, as the rework run briefs the job, so the preview shows its prompt.
    public function brief(): BuildBrief
    {
        return new BuildBrief($this->task->title."\n\n".$this->task->body, new Decisions(), $this->rework, TaskKind::fromLabels(new Labels(...$this->task->labels)));
    }
}
