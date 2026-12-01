<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys\Support;

// A process number together with the moment its process started (clock ticks since boot, from /proc/<pid>/stat), because the system gives the number to another process once the first one ended, and only the pair names one process. Not the environment or the command line: a parallel worker sets its process title, which overwrites both.
final readonly class RecordedProcess
{
    public function __construct(
        public int $pid,
        public int $started,
    ) {
    }

    // Null when this process has no readable entry, because a record without a start time could not tell it from a later holder of its number.
    public static function current(): ?self
    {
        $pid = getmypid();
        $started = false === $pid ? null : new ProcParents()->startOf($pid);

        return false === $pid || null === $started ? null : new self($pid, $started);
    }

    public function stillRuns(): bool
    {
        return new ProcParents()->startOf($this->pid) === $this->started;
    }

    // State T of the recorded start time, so neither a zombie nor a process that got the PID later.
    public function isStoppedIn(?ProcessEntry $entry): bool
    {
        return $entry?->start === $this->started && 'T' === $entry->state;
    }

    public function readAs(?ProcessEntry $entry): string
    {
        return match (true) {
            !$entry instanceof ProcessEntry => sprintf('PID %d is gone', $this->pid),
            $entry->start !== $this->started => sprintf('PID %d belongs to another process', $this->pid),
            default => sprintf('PID %d has the state %s and the parent %d', $this->pid, $entry->state, $entry->parent),
        };
    }
}
