<?php

declare(strict_types=1);

namespace Intakt\Core\Git\Contract;

// The merged commit is the head itself when the head already holds main, because then there is nothing to merge or push.
final readonly class PreparedMerge
{
    public function __construct(
        public string $project,
        public string $branch,
        public string $head,
        public string $merged,
    ) {
    }

    public function isNeeded(): bool
    {
        return $this->merged !== $this->head;
    }
}
