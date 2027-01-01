<?php

declare(strict_types=1);

namespace Intakt\Core\Git\UseCase\ListProtectedChanges;

use Intakt\Core\Git\Contract\GitServices;
use Intakt\Core\Git\Contract\Paths;
use Intakt\Core\Git\Contract\RepositoryAttributesRefused;
use Intakt\Core\Git\Contract\RevisedCommit;
use Intakt\Core\Git\Contract\UnchangedFloorPaths;
use Intakt\Core\Git\Domain\ApprovalFloors;
use Intakt\Core\Git\Domain\ChangeNotRead;
use Intakt\Core\Git\Domain\ProtectedPathRefused;
use NoDiscard;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

// File entries compared as the floor decision reads them (ListProtectedChanges): mode and object of each path in the commit's tree.
final readonly class UnchangedFloorPathsOfRepository implements UnchangedFloorPaths
{
    /**
     * @param array<string, array<string, list<string>>> $approvalFloors
     */
    public function __construct(
        private ChangedPaths $changed,
        #[Autowire(param: GitServices::APPROVAL_FLOORS)]
        private array $approvalFloors,
    ) {
    }

    #[NoDiscard]
    public function of(RevisedCommit $revised, string $answered): Paths
    {
        try {
            $this->changed->mustBeFullCommitName($revised->commit);
            $this->changed->mustBeFullCommitName($answered);
            $repository = $this->changed->repositoryAt($revised->repository);

            return new Paths(...$this->keptSince($repository, $answered, $revised));
        } catch (ChangeNotRead|RepositoryAttributesRefused|CommitNameRefused|ProtectedPathRefused) {
            return new Paths();
        }
    }

    /**
     * @return list<string>
     *
     * @throws ChangeNotRead
     * @throws RepositoryAttributesRefused
     * @throws ProtectedPathRefused
     */
    private function keptSince(string $repository, string $answered, RevisedCommit $revised): array
    {
        $floorPaths = $this->floorPathsOf($repository, $revised);
        if ([] === $floorPaths) {
            return [];
        }

        $this->changed->mustBeCommit($repository, $answered);
        $before = $this->changed->entriesOf($repository, $answered);
        $now = $this->changed->entriesOf($repository, $revised->commit);

        // Only a file both commits hold, because a path both lack has no entry that could be the same.
        return array_values(array_filter($floorPaths, static fn (string $path): bool => isset($before[$path], $now[$path]) && $before[$path] === $now[$path]));
    }

    // Of the change since it left main and not against main's tip, because the list must stay while main moves.
    /**
     * @return list<string>
     *
     * @throws ChangeNotRead
     * @throws RepositoryAttributesRefused
     * @throws ProtectedPathRefused
     */
    private function floorPathsOf(string $repository, RevisedCommit $revised): array
    {
        $this->changed->mustBeComplete($repository);
        $changes = $this->changed->sinceMergeBase($repository, $this->changed->mainOf($repository), $revised->commit);
        $floors = new ApprovalFloors($this->approvalFloors[$revised->project] ?? []);

        return array_column($floors->hitBy(array_values(array_unique(array_column($changes, 'path')))), 'path');
    }
}
