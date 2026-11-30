<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Domain;

use Intakt\Plugin\WorkSource\Contract\Task;

// A project's next task in the order of its work source, which competes for a free slot with the other projects' next tasks.
final readonly class Candidate
{
    public function __construct(
        public string $project,
        public Task $task,
    ) {
    }
}
