<?php

declare(strict_types=1);

namespace Intakt\Core\Git\UseCase\ListProtectedChanges;

use Intakt\Core\Git\Contract\BranchMerge;
use Intakt\Core\Git\Contract\LandingPaths;
use Intakt\Core\Git\Contract\LandingPathsNotRead;
use Intakt\Core\Git\Contract\Paths;
use Intakt\Core\Git\Contract\RepositoryAttributesRefused;
use Intakt\Core\Git\Domain\ChangeNotRead;
use Intakt\Core\Git\Domain\Mirrors;
use Intakt\Core\Git\Domain\ProjectNameRefused;
use NoDiscard;
use Override;

final readonly class LandingPathsOfMirrors implements LandingPaths
{
    public function __construct(
        private ChangedPaths $changed,
        private Mirrors $mirrors,
    ) {
    }

    #[Override]
    #[NoDiscard]
    public function of(BranchMerge $landing): Paths
    {
        try {
            $this->changed->mustBeFullCommitName($landing->main);
            $this->changed->mustBeFullCommitName($landing->head);
            $repository = $this->changed->repositoryAt($this->mirrors->pathOf($landing->project));

            return new Paths(...array_column($this->changed->between($repository, $landing->main, $landing->head), 'path'));
        } catch (ProjectNameRefused|CommitNameRefused|ChangeNotRead|RepositoryAttributesRefused $unreadable) {
            throw LandingPathsNotRead::of($landing, $unreadable);
        }
    }
}
