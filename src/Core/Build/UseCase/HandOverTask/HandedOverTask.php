<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\HandOverTask;

use Intakt\Core\Build\Contract\OutcomeCause;

// The pull request and its head name the outcome that is handed over, because a task built again and stopped again is a new outcome that needs its own comment and Needs-you item.
final readonly class HandedOverTask
{
    public function __construct(
        public string $project,
        public int $task,
        public OutcomeCause $cause,
        public string $change,
        public string $head,
    ) {
    }

    // Length-prefixed parts, so no project name or address can make the key of another hand-over; the subject of both records, the comment's key and the lock's name share it.
    public function key(): string
    {
        $parts = [$this->project, (string) $this->task, $this->change, $this->head];

        return 'task-hand-over-'.hash('sha256', implode('', array_map(static fn (string $part): string => strlen($part).':'.$part, $parts)));
    }
}
