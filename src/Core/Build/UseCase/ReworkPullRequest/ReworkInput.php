<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\ReworkPullRequest;

use Intakt\Core\Build\Contract\BuildBrief;
use Intakt\Core\Build\Contract\Decisions;
use Intakt\Core\Build\Contract\Rework;
use Intakt\Core\Build\Contract\TaskKind;
use Intakt\Core\Review\Contract\Labels;
use Intakt\Plugin\GitHubForge\Contract\ListedIssue;

// The task, the pull request's branch, what the builder is to fix and the head it was decided and assembled for, because the rework run builds that task on that branch from that head with it.
final readonly class ReworkInput
{
    public function __construct(
        public ListedIssue $task,
        public string $branch,
        public Rework $rework,
        public string $head,
    ) {
    }

    // The task's title, a blank line and its body, and the kind its labels name, as the rework run briefs the job, so the preview shows the prompt the job gets.
    public function brief(): BuildBrief
    {
        return new BuildBrief($this->task->title."\n\n".$this->task->body, new Decisions(), $this->rework, TaskKind::fromLabels(new Labels(...$this->task->labels)));
    }
}
