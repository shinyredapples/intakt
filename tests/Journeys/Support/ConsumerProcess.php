<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys\Support;

use Closure;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\MonotonicClock;
use Symfony\Component\Process\Process;

// One concurrent messenger consumer of a journey, started as the image's entrypoint starts its async consumer, so a journey can stop it with a signal and time how long it takes to end.
final class ConsumerProcess
{
    // The image's default (WORKER_MEMORY_CEILING_MB in the Dockerfile), so the consumer ends on the same limit as an install's.
    private const int MEMORY_LIMIT_MB = 256;

    private const float POLL_SECONDS = 0.05;

    // Room for a shell between a consumer and its worker, so a worker started through one still counts while a far descendant does not.
    private const int WORKER_DEPTH = 4;

    // "T", because that is how /proc/<pid>/stat spells a process stopped by a signal.
    private const string STOPPED = 'T';

    // A SIGSTOP takes hold asynchronously, so a process may run on for a moment after the send returned; a second is far more than the kernel needs.
    private const float STOP_SECONDS = 1.0;

    private ?float $signalledAt = null;

    /**
     * @param Closure(int): ?ProcessEntry $entryOf
     * @param Closure(int): ?string       $stateOf
     * @param Closure(int, int): bool     $send
     */
    public function __construct(
        private readonly Process $process,
        private readonly ClockInterface $clock,
        private readonly Closure $entryOf,
        private readonly Closure $stateOf,
        private readonly Closure $send = posix_kill(...),
    ) {
    }

    /**
     * @param array<string, string> $variables
     */
    public static function startedIn(string $projectDirectory, int $concurrency, array $variables): self
    {
        return self::startedWith($projectDirectory, self::command($concurrency), $variables);
    }

    // A command from command(), so a journey can add a low message limit or a fetch size after the entrypoint's options for one run.
    /**
     * @param list<string>          $command
     * @param array<string, string> $variables
     */
    public static function startedWith(string $projectDirectory, array $command, array $variables): self
    {
        $process = new Process($command, $projectDirectory, $variables, null, null);
        $process->start();

        $proc = new ProcParents();

        return new self($process, new MonotonicClock(), $proc->entryOf(...), $proc->stateOf(...));
    }

    // Further options after the entrypoint's, so a journey can set a low message limit or a fetch size for one run.
    /**
     * @param list<string> $options
     *
     * @return list<string>
     */
    public static function command(int $concurrency, array $options = []): array
    {
        return ['php', 'bin/console', 'messenger:consume', 'async', '--concurrency='.$concurrency, '--memory-limit='.self::MEMORY_LIMIT_MB.'M', '--time-limit=3600', '--quiet', ...$options];
    }

    public function exitCode(): ?int
    {
        return $this->process->getExitCode();
    }

    // Through the Process, which has not reaped its child yet, so the PID it signals is still the consumer's.
    public function kill(): void
    {
        if ($this->process->isRunning()) {
            $this->process->signal(SIGKILL);
        }
    }

    // The consumer and every process between it and the worker are stopped (SIGSTOP) from the top down before the check, because a stopped parent cannot reap its child, so the PID that passed the check is still the worker's when SIGKILL reaches it; each is checked as the child of the one stopped above it before it is stopped itself, and a stop that cannot be sent or never takes hold ends the kill, since a running parent could reap the worker and free its PID.
    public function killWorker(int $pid, int $processStart): bool
    {
        $line = $this->lineDownTo($pid);
        $stopped = [];

        try {
            foreach ($line as $level => $process) {
                $entry = 0 < $level ? ($this->entryOf)($process) : null;

                if ((0 < $level && $entry?->parent !== $line[$level - 1]) || !$this->stop($process, $entry, $stopped)) {
                    return false;
                }
            }

            return [] !== $line && ($this->entryOf)($pid)?->parent === array_last($line) && $this->isWorker($pid, $processStart) && ($this->send)($pid, SIGKILL);
        } finally {
            $this->continueStopped($stopped);
        }
    }

    public function signal(int $signal): void
    {
        $this->signalledAt = $this->now();
        $this->process->signal($signal);
    }

    // Null (late) whenever the measured time is over the limit, also when the consumer exits between the last poll and the check, because the time is measured after the exit is seen.
    public function endedWithin(float $seconds): ?float
    {
        $from = $this->signalledAt ?? $this->now();

        while ($this->process->isRunning() && $this->now() - $from <= $seconds) {
            $this->clock->sleep(self::POLL_SECONDS);
        }

        $ended = !$this->process->isRunning();
        $elapsed = $this->now() - $from;

        return $ended && $elapsed <= $seconds ? $elapsed : null;
    }

    // Asked before a journey kills a recorded worker (its PID and start time from its call record), so a PID the system gave to another process after the worker ended is never killed, also not a replacement worker of the same consumer.
    public function isWorker(int $pid, int $processStart): bool
    {
        $consumer = $this->process->getPid();
        // One read for the start time and the parent, because a PID reused between two reads would pair the recorded worker's start with the parent of the process that took its PID.
        $worker = ($this->entryOf)($pid);

        if (null === $consumer || !$this->process->isRunning() || null === $worker || $worker->start !== $processStart) {
            return false;
        }

        $parent = $worker->parent;
        $childStart = $worker->start;

        for ($depth = 1; $depth <= self::WORKER_DEPTH; ++$depth) {
            if ($consumer === $parent) {
                return true;
            }

            $entry = ($this->entryOf)($parent);

            // A parent always started before its child, so an entry that started later is a process that took a vanished parent's PID, not an ancestor.
            if (null === $entry || $entry->start > $childStart) {
                return false;
            }

            $parent = $entry->parent;
            $childStart = $entry->start;
        }

        return false;
    }

    // Read upward before anything is stopped, because killWorker() stops only the line this read found, the consumer first; empty when the worker is not within reach of a running consumer.
    /**
     * @return list<int>
     */
    private function lineDownTo(int $pid): array
    {
        $consumer = $this->process->getPid();

        if (null === $consumer || !$this->process->isRunning()) {
            return [];
        }

        $line = [];
        $parent = ($this->entryOf)($pid)?->parent;

        for ($depth = 1; null !== $parent && $depth <= self::WORKER_DEPTH; ++$depth) {
            array_unshift($line, $parent);

            if ($consumer === $parent) {
                return $line;
            }

            $parent = ($this->entryOf)($parent)?->parent;
        }

        return [];
    }

    // Kept in $stopped as soon as the stop is sent, with the entry it was checked by (none for the consumer, which its Process vouches for), because a process that got SIGSTOP needs its SIGCONT even when it has not read as stopped yet.
    /**
     * @param list<array{int, ?ProcessEntry}> $stopped
     */
    private function stop(int $process, ?ProcessEntry $entry, array &$stopped): bool
    {
        if (!($this->send)($process, SIGSTOP)) {
            return false;
        }

        $stopped[] = [$process, $entry];

        return $this->readsAsStopped($process);
    }

    // From the bottom up, each only while it is still the process that was stopped: the consumer while its Process has not reaped it, a process below it while it keeps its start time, because a PID that was reaped in between may already belong to an unrelated process, which started later; not its parent, because a stopped shell whose consumer died is handed to init (or a subreaper) and still needs its SIGCONT.
    /**
     * @param list<array{int, ?ProcessEntry}> $stopped
     */
    private function continueStopped(array $stopped): void
    {
        foreach (array_reverse($stopped) as [$process, $entry]) {
            $same = null === $entry ? $this->process->isRunning() : ($this->entryOf)($process)?->start === $entry->start;

            if ($same) {
                ($this->send)($process, SIGCONT);
            }
        }
    }

    private function readsAsStopped(int $pid): bool
    {
        $until = $this->now() + self::STOP_SECONDS;

        while (self::STOPPED !== ($this->stateOf)($pid)) {
            if ($this->now() >= $until) {
                return false;
            }

            $this->clock->sleep(self::POLL_SECONDS);
        }

        return true;
    }

    private function now(): float
    {
        return (float) $this->clock->now()->format('U.u');
    }
}
