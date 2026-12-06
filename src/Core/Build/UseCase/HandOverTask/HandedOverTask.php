<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\HandOverTask;

use Intakt\Core\Build\Contract\OutcomeCause;

final readonly class HandedOverTask
{
    public function __construct(
        public string $project,
        public int $task,
        public OutcomeCause $cause,
    ) {
    }

    // Length-prefixed, so no project name can make the key of another project's task; the subject of both records and the comment's key share it.
    public function key(): string
    {
        return 'task-hand-over-'.hash('sha256', strlen($this->project).':'.$this->project.':'.$this->task);
    }
}
