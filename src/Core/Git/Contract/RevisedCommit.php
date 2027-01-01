<?php

declare(strict_types=1);

namespace Intakt\Core\Git\Contract;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

// The git directory and not only the project, because a held commit was never pushed, so the project's mirror lacks it.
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
