<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Intakt\Plugin\Forge\Contract\AdvisoryBlocker;
use Intakt\Plugin\Forge\Contract\AdvisoryBlockers;
use Override;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

#[AsAlias(AdvisoryBlockers::class)]
final readonly class GitHubAdvisoryBlockers implements AdvisoryBlockers
{
    public function __construct(
        private MarkedIssues $issues,
        private WatchedRepositories $repositories,
    ) {
    }

    // An open issue is left as it is, because people work on it and its set of advisories has not changed.
    #[Override]
    public function fileOnce(string $project, AdvisoryBlocker $blocker, ?int $recorded): int
    {
        $repository = $this->repositories->addressOf($project);
        $path = $repository->path().'/issues';
        $mark = $this->markOf($project, $blocker);

        return $this->issues->standing($path, $mark, $recorded) ?? $this->issues->filed($path, $mark, ['title' => $blocker->title, 'body' => $mark->under($repository->otherProjectLinks()->unlinked($blocker->body))]);
    }

    #[Override]
    public function isClosed(string $project, int $issue): bool
    {
        return $this->issues->isClosed($this->repositories->addressOf($project)->path().'/issues', $issue);
    }

    // Hashed with the project, because two projects may share a repository and each repairs its own lock file; its length keeps the two parts apart.
    private function markOf(string $project, AdvisoryBlocker $blocker): IssueMark
    {
        return new IssueMark(GitHubOpenBlockers::LABEL, '<!-- intakt:advisory-blocker:'.hash('sha256', strlen($project).':'.$project.$blocker->set).' -->');
    }
}
