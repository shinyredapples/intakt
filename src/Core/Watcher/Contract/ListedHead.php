<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\Contract;

final readonly class ListedHead
{
    public function __construct(
        public string $project,
        public string $change,
        public string $head,
    ) {
    }
}
