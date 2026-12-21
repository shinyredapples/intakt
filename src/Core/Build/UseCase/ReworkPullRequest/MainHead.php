<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\ReworkPullRequest;

use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeBranch;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\ProjectForgeBranches;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

// From the forge the project lives on, both when a head is held and when the hold is checked, so the two commits compared come from one source.
final readonly class MainHead
{
    /**
     * @param iterable<ProjectForgeBranches> $forges
     */
    public function __construct(
        #[AutowireIterator(ProjectForgeBranches::class)]
        private iterable $forges,
    ) {
    }

    // Null rather than a failure, because a project on no forge, or a forge that names no default branch, has no main to move.
    /**
     * @throws ForgeReadFailed
     */
    public function of(string $project): ?CommitId
    {
        foreach ($this->forges as $forge) {
            $branches = $forge->of($project);

            if (null !== $branches) {
                return array_find($branches->branches(), static fn (ForgeBranch $branch): bool => $branch->isDefault)?->head;
            }
        }

        return null;
    }
}
