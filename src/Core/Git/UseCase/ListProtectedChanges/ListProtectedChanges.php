<?php

declare(strict_types=1);

namespace Intakt\Core\Git\UseCase\ListProtectedChanges;

use Intakt\Core\Git\Contract\BranchMerge;
use Intakt\Core\Git\Contract\Paths;
use Intakt\Core\Git\Contract\ProtectedChanges;
use Intakt\Core\Git\Contract\RepositoryAttributesRefused;
use Intakt\Core\Git\Domain\ChangedPath;
use Intakt\Core\Git\Domain\ChangeNotRead;
use Intakt\Core\Git\Domain\ProtectedPaths;
use NoDiscard;

final readonly class ListProtectedChanges
{
    public function __construct(
        private ChangedPaths $changed,
    ) {
    }

    /**
     * @throws CommitNameRefused
     */
    #[NoDiscard]
    public function of(string $repository, string $head, ProtectedPaths $protected): ProtectedChanges
    {
        $this->changed->mustBeFullCommitName($head);

        try {
            $repository = $this->changed->repositoryAt($repository);
            $changes = $this->changesOf($repository, $this->changed->mainOf($repository), $head);
        } catch (ChangeNotRead|RepositoryAttributesRefused $unreadable) {
            return ProtectedChanges::unreadable($unreadable->getMessage());
        }

        return ProtectedChanges::touching(new Paths(...$protected->touchedBy($changes)));
    }

    // Main as the landing read it and not as the repository's HEAD names it, because a landing fetches main without moving the mirror's own ref.
    /**
     * @throws CommitNameRefused
     */
    #[NoDiscard]
    public function ofLanding(string $repository, BranchMerge $landing, ProtectedPaths $protected): ProtectedChanges
    {
        $this->changed->mustBeFullCommitName($landing->head);
        $this->changed->mustBeFullCommitName($landing->main);

        try {
            $repository = $this->changed->repositoryAt($repository);
            $this->changed->mustBeCommit($repository, $landing->main);
            $changes = $this->changesOf($repository, $landing->main, $landing->head);
        } catch (ChangeNotRead|RepositoryAttributesRefused $unreadable) {
            return ProtectedChanges::unreadable($unreadable->getMessage());
        }

        return ProtectedChanges::touching(new Paths(...$protected->touchedBy($changes)));
    }

    /**
     * @return list<ChangedPath>
     *
     * @throws ChangeNotRead
     * @throws RepositoryAttributesRefused
     */
    private function changesOf(string $repository, string $main, string $head): array
    {
        $this->changed->mustBeCommit($repository, $head);
        $this->changed->mustBeComplete($repository);

        // Both, because a crafted merge can hide a revert or a deletion from a diff against one parent, and a change undone later in the branch leaves no trace in the whole diff.
        return [
            ...$this->changed->sinceMergeBase($repository, $main, $head),
            ...$this->changed->ofEachCommit($repository, $main, $head),
        ];
    }
}
