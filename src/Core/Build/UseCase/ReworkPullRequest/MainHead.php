<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\ReworkPullRequest;

use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeBranch;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\ProjectForgeBranches;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

// From the forge the project lives on, when a head is held and when the hold is checked, so the commits compared come from one source; a red head is compared in the clone, because only the clone can tell which commits a head holds.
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
        return $this->branchOf($project)?->head;
    }

    // With its name too, because a comparison with the head must read the same branch in the clone.
    /**
     * @throws ForgeReadFailed
     */
    public function branchOf(string $project): ?ForgeBranch
    {
        return ForgeBranch::mainOf($project, $this->forges);
    }
}
