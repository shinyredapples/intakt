<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Domain;

use Intakt\Plugin\WorkSource\Contract\Task;

// Only a project's next task competes for a free slot, because the order inside a project stays its work source's (plan T47).
final readonly class Candidate
{
    public function __construct(
        public string $project,
        public Task $task,
    ) {
    }
}
