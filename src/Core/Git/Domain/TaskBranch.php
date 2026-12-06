<?php

declare(strict_types=1);

namespace Intakt\Core\Git\Domain;

final readonly class TaskBranch
{
    public function __construct(
        public string $name,
        public ?SourceLine $source = null,
        // The commit the branch must be at for the clone to be made, because a rework must build on the head its decision accepted.
        public ?string $head = null,
    ) {
    }
}
