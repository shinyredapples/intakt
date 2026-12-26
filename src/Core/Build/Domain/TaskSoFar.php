<?php

declare(strict_types=1);

namespace Intakt\Core\Build\Domain;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

// What the task's earlier build jobs spent, because the per-task total counts every continuation, not only the build that runs.
#[Exclude]
final readonly class TaskSoFar
{
    public function __construct(
        public int $seconds,
        public int $tokens,
    ) {
    }

    // Held at PHP's largest integer, because a sum past it would turn into a float.
    public function plus(int $seconds, int $tokens): self
    {
        return new self($this->seconds + $seconds, $tokens > PHP_INT_MAX - $this->tokens ? PHP_INT_MAX : $this->tokens + $tokens);
    }
}
