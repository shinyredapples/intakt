<?php

declare(strict_types=1);

namespace Intakt\Core\Git\UseCase\ListProtectedChanges;

use Intakt\Core\Git\Contract\BranchMerge;
use Intakt\Core\Git\Contract\FloorDecision;
use Intakt\Core\Git\Contract\FloorHit;
use Intakt\Core\Git\Contract\Paths;
use Intakt\Core\Git\Contract\ProtectedChanges;
use Intakt\Core\Git\Contract\ProtectedDiff;
use Intakt\Core\Git\Contract\RepositoryAttributesRefused;
use Intakt\Core\Git\Domain\ApprovalFloors;
use Intakt\Core\Git\Domain\ChangedPath;
use Intakt\Core\Git\Domain\ChangeNotRead;
use Intakt\Core\Git\Domain\ComparedHead;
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

    // The head against the repository's main of this moment, for every later read of it. Null unless that main holds the newest main in the head, because an older one shows main's own changes as the head's; also when that cannot be told.
    /**
     * @throws CommitNameRefused
     */
    #[NoDiscard]
    public function againstMain(string $repository, string $head, string $newestMainInHead): ?ComparedHead
    {
        $this->changed->mustBeFullCommitName($head);
        $this->changed->mustBeFullCommitName($newestMainInHead);

        try {
            $repository = $this->changed->repositoryAt($repository);
            $main = $this->changed->mainOf($repository);

            return $this->changed->isHeldBy($repository, $main, $newestMainInHead) ? new ComparedHead($repository, $main, $head) : null;
        } catch (ChangeNotRead|RepositoryAttributesRefused) {
            return null;
        }
    }

    // Null when the change cannot be read. The digest covers each protected path on no floor with what the head changes there against each merge base, so it stays only while the same change would reach main.
    #[NoDiscard]
    public function diffOf(ComparedHead $compared, ProtectedPaths $protected, ApprovalFloors $floors): ?ProtectedDiff
    {
        [$repository, $main, $head] = [$compared->repository, $compared->main, $compared->head];

        try {
            $this->changed->mustBeCommit($repository, $head);
            $this->changed->mustBeComplete($repository);
            $sinceEachBase = array_map(fn (string $base): array => $this->changed->between($repository, $base, $head), $this->changed->mergeBases($repository, $main, $head));
            // Each commit against its own merge base too, so a path changed and put back counts, while an earlier merge of main does not list what main added.
            $paths = $protected->touchedBy([...array_merge(...$sinceEachBase), ...$this->changed->ofEachCommitSinceItsMergeBase($repository, $main, $head)]);
            $hits = $floors->hitBy($paths);
            $floor = [] === $hits ? null : $this->floorDecisionOf($hits, $this->changed->entriesOf($repository, $head));
        } catch (ChangeNotRead|RepositoryAttributesRefused) {
            return null;
        }

        $others = array_values(array_diff($paths, array_column($hits, 'path')));

        return new ProtectedDiff(new Paths(...$others), $this->digestOf($others, array_map(static fn (array $changes): array => array_column($changes, 'record', 'path'), $sinceEachBase)), $floor);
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

    // By the head's own entries and not by its change against main, because an approval of a floor covers what each file is. A path the head lacks, deleted or renamed away, has an empty entry.
    /**
     * @param non-empty-list<FloorHit> $hits
     * @param array<string, string>    $entries
     */
    private function floorDecisionOf(array $hits, array $entries): FloorDecision
    {
        $states = array_map(static fn (FloorHit $hit): array => [array_column($hit->floors, 'value'), $hit->path, $entries[$hit->path] ?? ''], $hits);

        // Serialized, because a path may hold any byte and each name's end is marked.
        return new FloorDecision(hash('sha256', serialize($states)), $hits);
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
