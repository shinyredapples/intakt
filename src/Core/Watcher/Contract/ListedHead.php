<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\Contract;

// The head the newest listing holds for a pull request of a project, as ListedHeads::headOf() gives it.
final readonly class ListedHead
{
    public function __construct(
        public string $project,
        public string $change,
        public string $head,
    ) {
    }
}
