<?php

declare(strict_types=1);

namespace Intakt\Core\Git\UseCase\ListProtectedChanges;

use Intakt\Core\Git\Contract\BranchMerge;
use Intakt\Core\Git\Contract\Paths;
use Intakt\Core\Git\Contract\ProtectedChanges;
use Intakt\Core\Git\Contract\ProtectedDiff;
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
            $main = $this->changed->mainOf($repository);
            $changes = [...$this->wholeChange($repository, $main, $head), ...$this->changed->ofEachCommit($repository, $main, $head)];
        } catch (ChangeNotRead|RepositoryAttributesRefused $unreadable) {
            return ProtectedChanges::unreadable($unreadable->getMessage());
        }

        return ProtectedChanges::touching(new Paths(...$protected->touchedBy($changes)));
    }

    // Whether the repository's main holds this commit, because a head read against an older main than it holds shows main's own changes as its own. False when that cannot be told.
    /**
     * @throws CommitNameRefused
     */
    #[NoDiscard]
    public function hasOnMain(string $repository, string $commit): bool
    {
        $this->changed->mustBeFullCommitName($commit);

        try {
            $repository = $this->changed->repositoryAt($repository);

            return $this->changed->isHeldBy($repository, $this->changed->mainOf($repository), $commit);
        } catch (ChangeNotRead|RepositoryAttributesRefused) {
            return false;
        }
    }

    // Null when the change cannot be read. The digest covers each protected path with what the head changes there against each merge base, so it stays only while the same change would reach main.
    /**
     * @throws CommitNameRefused
     */
    #[NoDiscard]
    public function diffOf(string $repository, string $head, ProtectedPaths $protected): ?ProtectedDiff
    {
        $this->changed->mustBeFullCommitName($head);

        try {
            $repository = $this->changed->repositoryAt($repository);
            $main = $this->changed->mainOf($repository);
            $this->changed->mustBeCommit($repository, $head);
            $this->changed->mustBeComplete($repository);
            $sinceEachBase = array_map(fn (string $base): array => $this->changed->between($repository, $base, $head), $this->changed->mergeBases($repository, $main, $head));
            // Each commit against its own merge base too, so a path changed and put back counts, while an earlier merge of main does not list what main added.
            $paths = $protected->touchedBy([...array_merge(...$sinceEachBase), ...$this->changed->ofEachCommitSinceItsMergeBase($repository, $main, $head)]);
        } catch (ChangeNotRead|RepositoryAttributesRefused) {
            return null;
        }

        return new ProtectedDiff(new Paths(...$paths), $this->digestOf($paths, array_map(static fn (array $changes): array => array_column($changes, 'record', 'path'), $sinceEachBase)));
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
            // Each commit compared with the main it builds on too, because an earlier landing leaves its merge of main on the branch and main moves on.
            $changes = [...$this->wholeChange($repository, $landing->main, $landing->head), ...$this->changed->ofEachCommitSinceItsMergeBase($repository, $landing->main, $landing->head)];
        } catch (ChangeNotRead|RepositoryAttributesRefused $unreadable) {
            return ProtectedChanges::unreadable($unreadable->getMessage());
        }

        return ProtectedChanges::touching(new Paths(...$protected->touchedBy($changes)));
    }

    // Read beside the commits of the branch, because a crafted merge can hide a revert or a deletion from a diff against one parent, and a change undone later in the branch leaves no trace in the whole diff.
    /**
     * @return list<ChangedPath>
     *
     * @throws ChangeNotRead
     * @throws RepositoryAttributesRefused
     */
    private function wholeChange(string $repository, string $main, string $head): array
    {
        $this->changed->mustBeCommit($repository, $head);
        $this->changed->mustBeComplete($repository);

        return $this->changed->sinceMergeBase($repository, $main, $head);
    }

    /**
     * @param list<string>                $paths
     * @param list<array<string, string>> $recordsSinceEachBase
     */
    private function digestOf(array $paths, array $recordsSinceEachBase): string
    {
        $changes = [];
        foreach ($paths as $path) {
            // In one order, because git promises none for the merge bases.
            $records = array_unique(array_map(static fn (array $records): string => $records[$path] ?? '', $recordsSinceEachBase));
            sort($records, SORT_STRING);
            $changes[] = [$path, $records];
        }

        // Serialized, because a path may hold any byte and each name's end is marked.
        return hash('sha256', serialize($changes));
    }
}
