<?php

declare(strict_types=1);

namespace Intakt\Plugin\LocalGitForge\Infrastructure;

use Intakt\Core\Git\Contract\ArchivedHeadPush;
use Intakt\Core\Watcher\Contract\WatcherServices;
use Intakt\Plugin\Forge\Contract\ForgeBranches;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\ProjectForgeBranches;
use Intakt\Plugin\LocalGitForge\Contract\LocalRepository;
use Intakt\Plugin\LocalGitForge\Contract\RepositoryNotFound;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class LocalProjectBranches implements ProjectForgeBranches
{
    /**
     * @param array<string, array{repository: string, base: string, github?: string}> $projects
     */
    public function __construct(
        #[Autowire(param: WatcherServices::PROJECTS)]
        private array $projects,
        private ArchivedHeadPush $archivedHeads,
    ) {
    }

    public function of(string $project): ?ForgeBranches
    {
        $watch = $this->projects[$project] ?? null;

        // A project with a `github` key lives on GitHub; its `repository` is only a local checkout, which a restore must not write to.
        if (null === $watch || isset($watch['github'])) {
            return null;
        }

        try {
            return new LocalForgeBranches(LocalRepository::existingAt($watch['repository'], $watch['base']), $this->archivedHeads);
        } catch (RepositoryNotFound $missing) {
            throw new ForgeReadFailed($missing->getMessage(), 0, $missing);
        }
    }
}
