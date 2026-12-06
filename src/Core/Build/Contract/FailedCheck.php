<?php

declare(strict_types=1);

namespace Intakt\Core\Build\Contract;

// Outside text, because a workflow's name is whatever the project's CI definition calls it.
final readonly class FailedCheck
{
    public function __construct(
        public string $name,
    ) {
    }
}
