<?php

declare(strict_types=1);

namespace Intakt\Core\Git\Contract;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

// One commit of a project's change in the git directory that holds it, which can be a local one that was never pushed.
#[Exclude]
final readonly class RevisedCommit
{
    public function __construct(
        public string $project,
        public string $repository,
        public string $commit,
    ) {
    }
}
