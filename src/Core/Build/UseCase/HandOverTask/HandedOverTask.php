<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\HandOverTask;

use Intakt\Core\Build\Contract\OutcomeCause;

// The task's newest build step names the outcome that is handed over, not the head, because only a new build by Intakt makes a new outcome that needs its own comment and Needs-you item, and a head a person pushed at the limit is no such build (#4504, D2).
final readonly class HandedOverTask
{
    public function __construct(
        public string $project,
        public int $task,
        public OutcomeCause $cause,
        public string $change,
        public string $head,
        public string $buildStep,
    ) {
    }

    // Length-prefixed parts, so no project name or address can make the key of another hand-over; the subject of both records, the comment's key and the lock's name share it.
    public function key(): string
    {
        $parts = [$this->project, (string) $this->task, $this->change, $this->buildStep];

        return 'task-hand-over-'.hash('sha256', implode('', array_map(static fn (string $part): string => strlen($part).':'.$part, $parts)));
    }
}
