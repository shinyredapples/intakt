<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Intakt\Core\Git\Contract\ArchivedHeadPush;
use Intakt\Plugin\Forge\Contract\ForgeBranches;
use Intakt\Plugin\Forge\Contract\ProjectForgeBranches;

final readonly class GitHubProjectBranches implements ProjectForgeBranches
{
    public function __construct(
        private WatchedRepositories $repositories,
        private GitHubBranchCalls $calls,
        private ArchivedHeadPush $archivedHeads,
    ) {
    }

    public function of(string $project): ?ForgeBranches
    {
        if (null === $this->repositories->nameOf($project)) {
            return null;
        }

        return new GitHubForgeBranches($this->repositories->addressOf($project), $this->calls, $this->archivedHeads);
    }
}
