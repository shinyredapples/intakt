<?php

declare(strict_types=1);

namespace Intakt\Core\Build\Domain;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

// What the task's earlier build jobs took: the seconds from the times the orchestrator wrote to the ledger, which the builder cannot forge, and the tokens their rows recorded, which can only bring the per-task total forward.
#[Exclude]
final readonly class TaskSoFar
{
    public function __construct(
        public int $seconds,
        public int $tokens,
    ) {
    }
}
