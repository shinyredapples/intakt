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

    // A second, because a stop lands within milliseconds even on a busy machine while a journey step must stay far below its limit.
    private const float STOP_WAIT_SECONDS = 1.0;

    // Stopped or a zombie, because neither can exit and free its PID before the consumer reaps it, so a kill sent in that state reaches no other process.
    private const array HOLDS_ITS_PID = ['T', 'Z'];

    // Room for a shell between a consumer and its worker, so a worker started through one still counts while a far descendant does not.
    private const int WORKER_DEPTH = 4;

    private ?float $signalledAt = null;

    /**
     * @param Closure(int): ?ProcessEntry $entryOf
     */
    public function __construct(
        private readonly Process $process,
        private readonly ClockInterface $clock,
        private readonly Closure $entryOf,
    ) {
    }

    /**
     * @param array<string, string> $variables
     */
    public static function startedIn(string $projectDirectory, int $concurrency, array $variables): self
    {
        $process = new Process(self::command($concurrency), $projectDirectory, $variables, null, null);
        $process->start();

        return new self($process, new MonotonicClock(), new ProcParents()->entryOf(...));
    }

    /**
     * @return list<string>
     */
    public static function command(int $concurrency): array
    {
        return ['php', 'bin/console', 'messenger:consume', 'async', '--concurrency='.$concurrency, '--memory-limit='.self::MEMORY_LIMIT_MB.'M', '--time-limit=3600', '--quiet'];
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

    // Stops the worker and the shells between it and the consumer, top first, and kills them only once every one reads as stopped, so a worker never respawns or exits between the stop and the kill. Returns false, leaving the stopped ones that were not killed running again, when a stop or a kill could not be sent, a process did not read as stopped in time or one no longer reads as the recorded, stopped process right before its kill; the recorded PID may by now belong to another process, which the start time read after the stop and before the kill shows.
    /**
     * @param ?Closure(int, int): bool $send
     */
    public function killWorker(int $pid, int $processStart, ?Closure $send = null): bool
    {
        $send ??= posix_kill(...);
        $chain = $this->chainOf($pid, $processStart);

        return [] !== $chain && $this->stopped($chain, $send) && $this->killed($chain, $send);
    }

    // Walked again instead of trusting isWorker(), because the worker can be reparented between the two walks.
    /**
     * @return list<WorkerLevel>
     */
    private function chainOf(int $pid, int $processStart): array
    {
        if (!$this->isWorker($pid, $processStart)) {
            return [];
        }

        $worker = ($this->entryOf)($pid);

        if (null === $worker || $worker->start !== $processStart) {
            return [];
        }

        return $this->chainAbove(new WorkerLevel($pid, $worker->start), $worker->parent);
    }

    // Nothing unless the walk ends at the consumer and every parent started no later than its child, so no process outside the consumer's tree is ever signalled.
    /**
     * @return list<WorkerLevel>
     */
    private function chainAbove(WorkerLevel $worker, int $parent): array
    {
        $consumer = $this->process->getPid();
        $chain = [$worker];
        $current = $parent;
        $childStart = $worker->start;

        for ($depth = 2; $depth <= self::WORKER_DEPTH && $current !== $consumer; ++$depth) {
            $entry = ($this->entryOf)($current);

            if (null === $entry || $entry->start > $childStart) {
                return [];
            }

            array_unshift($chain, new WorkerLevel($current, $entry->start));
            $childStart = $entry->start;
            $current = $entry->parent;
        }

        return $current === $consumer ? $chain : [];
    }

    /**
     * @param non-empty-list<WorkerLevel> $chain
     * @param Closure(int, int): bool     $send
     */
    private function stopped(array $chain, Closure $send): bool
    {
        $stopped = [];

        foreach ($chain as $level) {
            if (!$send($level->pid, SIGSTOP)) {
                $this->resume($stopped, $send);

                return false;
            }

            $stopped[] = $level;

            if (!$this->readsAsStopped($level)) {
                $this->resume($stopped, $send);

                return false;
            }
        }

        return true;
    }

    /**
     * @param non-empty-list<WorkerLevel> $stopped
     * @param Closure(int, int): bool     $send
     */
    private function killed(array $stopped, Closure $send): bool
    {
        $left = array_reverse($stopped);

        while ([] !== $left) {
            // A kill that is not sent leaves the processes not yet killed stopped, so they are resumed rather than left hanging.
            if (!$this->stillHoldsItsPid($left[0]) || !$send($left[0]->pid, SIGKILL)) {
                $this->resumeTheRecorded(array_reverse($left), $send);

                return false;
            }

            array_shift($left);
        }

        return true;
    }

    // Read again right before each kill, because a process whose stop was verified can be killed from outside and reaped by the consumer while the levels below it stop, and its PID then goes to another process. A zombie counts, because it holds its PID until it is reaped.
    private function stillHoldsItsPid(WorkerLevel $level): bool
    {
        $entry = ($this->entryOf)($level->pid);

        return null !== $entry && $entry->start === $level->start && in_array($entry->state, self::HOLDS_ITS_PID, true);
    }

    // Only those that still read as the recorded process, so a process that took the PID of a stopped one is never resumed in its place.
    /**
     * @param list<WorkerLevel>       $stopped
     * @param Closure(int, int): bool $send
     */
    private function resumeTheRecorded(array $stopped, Closure $send): void
    {
        $this->resume(array_values(array_filter($stopped, fn (WorkerLevel $level): bool => ($this->entryOf)($level->pid)?->start === $level->start)), $send);
    }

    /**
     * @param list<WorkerLevel>       $stopped
     * @param Closure(int, int): bool $send
     */
    private function resume(array $stopped, Closure $send): void
    {
        foreach ($stopped as $level) {
            $send($level->pid, SIGCONT);
        }
    }

    private function readsAsStopped(WorkerLevel $level): bool
    {
        $until = $this->now() + self::STOP_WAIT_SECONDS;

        do {
            $entry = ($this->entryOf)($level->pid);

            // Another start time shows that the PID went to another process before the stop arrived, because a process keeps its start time for life.
            if (null === $entry || $entry->start !== $level->start) {
                return false;
            }

            if ('T' === $entry->state) {
                return true;
            }

            $this->clock->sleep(self::POLL_SECONDS);
        } while ($this->now() < $until);

        return false;
    }

    private function now(): float
    {
        return (float) $this->clock->now()->format('U.u');
    }
}
