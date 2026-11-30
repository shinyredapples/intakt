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

    // A second, because a stop lands within milliseconds even on a busy machine while a journey step must stay far below its 120 seconds.
    private const float STOP_WAIT_SECONDS = 1.0;

    // Stopped or a zombie, because neither can exit and free its PID before its parent reaps it, so a kill sent in that state reaches no other process.
    private const array HOLDS_ITS_PID = ['T', 'Z'];

    private ?float $signalledAt = null;

    /**
     * @param Closure(int): ?ProcessEntry $entryOf
     * @param Closure(int, int): bool     $send
     */
    public function __construct(
        private readonly Process $process,
        private readonly ClockInterface $clock,
        private readonly Closure $entryOf,
        private readonly Closure $send = posix_kill(...),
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
        return [] !== $this->chainOf($pid, $processStart);
    }

    // Stops the shells between the consumer and the worker and then the worker, top first, each only once the one above reads as stopped, and kills them, worker first, only once every one does, so none can exit, respawn or free its PID between the check and the kill. Returns false, and resumes what it stopped, when a stop or kill cannot be sent, a process does not read as stopped within about a second, or a process no longer reads as the recorded one: the PID may have gone to another process between isWorker() and the signal.
    public function killWorker(int $pid, int $processStart): bool
    {
        $chain = $this->chainOf($pid, $processStart);

        return [] !== $chain && $this->stopped($chain) && $this->killed($chain);
    }

    // From the consumer's child down to the worker, or empty when the PID is not the recorded worker, because the stop must start at the top so no level can respawn the one below.
    /**
     * @return list<RecordedProcess>
     */
    private function chainOf(int $pid, int $processStart): array
    {
        $consumer = $this->process->getPid();
        // One read for the start time and the parent, because a PID reused between two reads would pair the recorded worker's start with the parent of the process that took its PID.
        $worker = ($this->entryOf)($pid);

        if (null === $consumer || !$this->process->isRunning() || null === $worker || $worker->start !== $processStart) {
            return [];
        }

        $chain = [new RecordedProcess($pid, $worker->start)];
        $parent = $worker->parent;
        $childStart = $worker->start;

        for ($depth = 1; $depth <= self::WORKER_DEPTH; ++$depth) {
            if ($consumer === $parent) {
                return $chain;
            }

            $entry = ($this->entryOf)($parent);

            // A parent always started before its child, so an entry that started later is a process that took a vanished parent's PID, not an ancestor.
            if (null === $entry || $entry->start > $childStart) {
                return [];
            }

            array_unshift($chain, new RecordedProcess($parent, $entry->start));
            $parent = $entry->parent;
            $childStart = $entry->start;
        }

        return [];
    }

    /**
     * @param non-empty-list<RecordedProcess> $chain
     */
    private function stopped(array $chain): bool
    {
        $stopped = [];

        foreach ($chain as $level) {
            if (!($this->send)($level->pid, SIGSTOP)) {
                $this->resume($stopped);

                return false;
            }

            $stopped[] = $level;

            if (!$this->readsAsStopped($level)) {
                $this->resume($stopped);

                return false;
            }
        }

        return true;
    }

    /**
     * @param list<RecordedProcess> $stopped
     */
    private function resume(array $stopped): void
    {
        foreach ($stopped as $level) {
            ($this->send)($level->pid, SIGCONT);
        }
    }

    private function readsAsStopped(RecordedProcess $level): bool
    {
        $until = $this->now() + self::STOP_WAIT_SECONDS;

        do {
            $entry = ($this->entryOf)($level->pid);

            // Another start time shows that the PID went to another process before the stop arrived, because a process keeps its start time for life.
            if (null === $entry || $entry->start !== $level->started) {
                return false;
            }

            if ('T' === $entry->state) {
                return true;
            }

            $this->clock->sleep(self::POLL_SECONDS);
        } while ($this->now() < $until);

        return false;
    }

    /**
     * @param non-empty-list<RecordedProcess> $chain
     */
    private function killed(array $chain): bool
    {
        $left = array_reverse($chain);

        while ([] !== $left) {
            // Read again right before each kill, because a stopped process can still be killed from outside and reaped while the levels below it are killed, and its PID then goes to another process.
            if (!$this->holdsItsPid($left[0]) || !($this->send)($left[0]->pid, SIGKILL)) {
                $this->resumeTheRecorded(array_reverse($left));

                return false;
            }

            array_shift($left);
        }

        return true;
    }

    private function holdsItsPid(RecordedProcess $level): bool
    {
        $entry = ($this->entryOf)($level->pid);

        return null !== $entry && $entry->start === $level->started && in_array($entry->state, self::HOLDS_ITS_PID, true);
    }

    // Only those that still read as the recorded process, so a process that took the PID of a stopped one is never resumed in its place.
    /**
     * @param list<RecordedProcess> $stopped
     */
    private function resumeTheRecorded(array $stopped): void
    {
        $this->resume(array_values(array_filter($stopped, fn (RecordedProcess $level): bool => ($this->entryOf)($level->pid)?->start === $level->started)));
    }

    private function now(): float
    {
        return (float) $this->clock->now()->format('U.u');
    }
}
