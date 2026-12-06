<?php

declare(strict_types=1);

namespace Intakt\Core\BranchCleanup\UseCase\RestoreBranch;

use Intakt\Core\Git\Contract\ArchivedBranch;
use Intakt\Core\Git\Contract\BranchArchive;
use Intakt\Core\Git\Contract\BranchNotArchived;
use Intakt\Plugin\Forge\Contract\BranchRestore;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeBranches;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\Forge\Contract\ProjectForgeBranches;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

final readonly class RestoreBranch
{
    /**
     * @param iterable<ProjectForgeBranches> $forges
     */
    public function __construct(
        private BranchArchive $archive,
        #[AutowireIterator(ProjectForgeBranches::class)]
        private iterable $forges,
    ) {
    }

    /**
     * @throws BranchNotArchived
     * @throws ForgeReadFailed
     * @throws ForgeWriteFailed
     * @throws ForgeRateLimited
     */
    public function restore(string $project, string $branch): ArchivedBranch
    {
        $newest = $this->archive->newestOf($project, $branch);
        // The forge pushes the archived commit and refuses a branch that exists, so the restore never overwrites and never makes a ref from an id.
        $this->forgeOf($project)->restore(new BranchRestore($project, $branch, new CommitId($newest->head->commit)));

        return $newest;
    }

    private function forgeOf(string $project): ForgeBranches
    {
        foreach ($this->forges as $forge) {
            $branches = $forge->of($project);

            if (null !== $branches) {
                return $branches;
            }
        }

        throw new ForgeReadFailed(sprintf('The project "%s" has no watch section that names its forge.', $project));
    }
}
