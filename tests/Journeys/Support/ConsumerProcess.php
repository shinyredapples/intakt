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

    private ?float $signalledAt = null;

    private string $killRefusal = '';

    private string $lastCheck = '';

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
     * @param list<string>          $command
     * @param array<string, string> $variables
     */
    public static function startedIn(string $projectDirectory, array $command, array $variables): self
    {
        $process = new Process($command, $projectDirectory, $variables, null, null);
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

    // Beside the entrypoint's options, because the image sets no message limit and a journey sets a low one only to see a consumer end on it.
    /**
     * @return list<string>
     */
    public static function commandWithMessageLimit(int $concurrency, int $messages): array
    {
        return [...self::command($concurrency), '--limit='.$messages];
    }

    public function signal(int $signal): void
    {
        $this->signalledAt = $this->now();
        $this->process->signal($signal);
    }

    public function isRunning(): bool
    {
        return $this->process->isRunning();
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

    // Stops the consumer, then the shells between it and the worker, then the worker, each only once the one above reads as stopped, and kills them, worker first, only once every one does. A stopped parent cannot reap its child (neither PHP nor sh ignores SIGCHLD), so a stopped chain holds its PIDs unless a level is killed from outside, which hands its child to a parent that can reap; each kill therefore reads its level and the level above again first. Returns false, and resumes only what it stopped itself, when a stop or kill cannot be sent, a process does not read as stopped within about a second, or a process no longer reads as the recorded, stopped child of the stopped one above: the PID may have gone to another process between isWorker() and that parent's stop, or after an outside kill of the parent.
    public function killWorker(int $pid, int $processStart): bool
    {
        $killed = $this->isKilled($pid, $processStart);
        $this->killRefusal = $this->lastCheck;

        return $killed;
    }

    // The step and the state that made the last killWorker() return false, so that a failed test names it; empty after a kill.
    public function killRefusal(): string
    {
        return $this->killRefusal;
    }

    // As Docker ends a container once the entrypoint's grace is over: the consumer is stopped first and never resumed, so it cannot settle the messages of the workers killed under it, then each recorded worker is killed and the consumer last. Returns false, with the consumer resumed so that a later signal still ends it, when a step cannot be done; killRefusal() names the step.
    /**
     * @param list<RecordedProcess> $workers
     */
    public function killedWithItsWorkers(array $workers): bool
    {
        $consumer = $this->recordedConsumer();

        if (!$consumer instanceof RecordedProcess) {
            $this->killRefusal = 'the consumer has ended';

            return false;
        }

        if (!$this->stoppedForGood($consumer)) {
            $this->killRefusal = $this->lastCheck;

            return false;
        }

        if (!array_all($workers, fn (RecordedProcess $worker): bool => $this->killWorker($worker->pid, $worker->started))) {
            $this->resume([$consumer]);

            return false;
        }

        if (!($this->send)($consumer->pid, SIGKILL)) {
            $this->resume([$consumer]);
            $this->killRefusal = 'SIGKILL not sent to the consumer';

            return false;
        }

        return true;
    }

    private function isKilled(int $pid, int $processStart): bool
    {
        $consumer = $this->recordedConsumer();

        if (!$consumer instanceof RecordedProcess) {
            $this->lastCheck = 'the consumer has ended';

            return false;
        }

        $chain = $this->chainOf($pid, $processStart);

        if ([] === $chain) {
            return false;
        }

        $stoppedHere = $this->stoppedTopDown([$consumer, ...$chain]);

        if (null === $stoppedHere) {
            return false;
        }

        $alive = $this->killedBottomUp($consumer, $chain);
        // A killed level is never resumed, because once the level above it is killed as well the system reaps it and its PID may already be another process's.
        $this->resume(array_values(array_filter($stoppedHere, static fn (RecordedProcess $level): bool => in_array($level, [$consumer, ...$alive], true))));

        return [] === $alive;
    }

    // Resumed again when it never reads as stopped, because a consumer left stopped could not end on a later signal.
    private function stoppedForGood(RecordedProcess $consumer): bool
    {
        if (!($this->send)($consumer->pid, SIGSTOP)) {
            return $this->refusedAs('SIGSTOP not sent', $consumer, ($this->entryOf)($consumer->pid));
        }

        if ($this->readsAsStopped($consumer)) {
            return true;
        }

        $this->resume([$consumer]);

        return false;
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

        $recorded = new RecordedProcess($pid, $processStart);
        $this->refusedAs('no worker of the consumer', $recorded, $worker);

        if (null === $consumer || !$this->process->isRunning() || null === $worker || $worker->start !== $processStart) {
            return [];
        }

        $chain = [$recorded];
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

    // Set before a check decides, so that it names the very entry the check read; always false, so that a refusal can return it.
    private function refusedAs(string $refusal, RecordedProcess $process, ?ProcessEntry $entry): false
    {
        $this->lastCheck = $refusal.': '.$process->readAs($entry);

        return false;
    }

    // Our own child, so its PID stays ours until this process reaps it and needs no parent check.
    private function recordedConsumer(): ?RecordedProcess
    {
        $pid = $this->process->getPid();

        if (null === $pid) {
            return null;
        }

        $entry = ($this->entryOf)($pid);

        return null === $entry ? null : new RecordedProcess($pid, $entry->start);
    }

    // The processes this call stopped, top first, or null after it resumed them on a failure. A process already stopped is not stopped again and never resumed here, because whoever stopped it owns that stop.
    /**
     * @param non-empty-list<RecordedProcess> $levels
     *
     * @return ?list<RecordedProcess>
     */
    private function stoppedTopDown(array $levels): ?array
    {
        $stoppedHere = [];
        $above = null;

        foreach ($levels as $level) {
            // Read again once the level above is stopped, because before that a level could exit, be reaped and leave its PID to another process; from here on it cannot.
            $entry = ($this->entryOf)($level->pid);

            if (!$this->isTheRecordedChildOfAStopped($entry, $level, $above) || !$this->stopUnlessStopped($level, $entry, $stoppedHere)) {
                $this->resume($stoppedHere);

                return null;
            }

            $above = $level;
        }

        return $stoppedHere;
    }

    // The parent is read after the level's entry, before a stop as before a kill: a stopped parent that is killed from outside becomes a zombie whose child goes to another parent, which can reap it, so the child's PID is held only while it reads as the child of a parent that still reads as stopped.
    /**
     * @phpstan-assert-if-true !null $entry
     */
    private function isTheRecordedChildOfAStopped(?ProcessEntry $entry, RecordedProcess $level, ?RecordedProcess $above): bool
    {
        $this->refusedAs('not the recorded child of a stopped parent', $level, $entry);

        return $entry instanceof ProcessEntry && $entry->start === $level->started
            && (!$above instanceof RecordedProcess || ($entry->parent === $above->pid && $this->stillReadsAsStopped($above)));
    }

    /**
     * @param list<RecordedProcess> $stoppedHere
     *
     * @param-out list<RecordedProcess> $stoppedHere
     */
    private function stopUnlessStopped(RecordedProcess $level, ProcessEntry $entry, array &$stoppedHere): bool
    {
        if ('T' === $entry->state) {
            return true;
        }

        if (!($this->send)($level->pid, SIGSTOP)) {
            return $this->refusedAs('SIGSTOP not sent', $level, $entry);
        }

        $stoppedHere[] = $level;

        return $this->readsAsStopped($level);
    }

    // Only the levels not killed, top first, because a killed level must never be resumed once the system may have reaped it.
    /**
     * @param non-empty-list<RecordedProcess> $chain
     *
     * @return list<RecordedProcess>
     */
    private function killedBottomUp(RecordedProcess $consumer, array $chain): array
    {
        $levels = [$consumer, ...$chain];

        for ($level = count($levels) - 1; $level >= 1; --$level) {
            if (!$this->isStillHeld($levels[$level], $levels[$level - 1]) || !($this->send)($levels[$level]->pid, SIGKILL)) {
                return array_slice($chain, 0, $level);
            }
        }

        // Cleared, because the checks above set it before they pass.
        $this->lastCheck = '';

        return [];
    }

    // Read again right before the kill, because the level must itself still read as stopped then. Without a pidfd (PHP has none) the time between this read and the kill stays open; it is short, but has no bound, since this process can be descheduled in between.
    private function isStillHeld(RecordedProcess $level, RecordedProcess $above): bool
    {
        $entry = ($this->entryOf)($level->pid);

        if (!$this->isTheRecordedChildOfAStopped($entry, $level, $above)) {
            return false;
        }

        $this->refusedAs('SIGKILL not sent', $level, $entry);

        return 'T' === $entry->state;
    }

    // Its recorded start time and state T, so not a zombie left by an outside kill.
    private function stillReadsAsStopped(RecordedProcess $level): bool
    {
        $entry = ($this->entryOf)($level->pid);
        $this->refusedAs('the parent is not stopped', $level, $entry);

        return $level->isStoppedIn($entry);
    }

    // Bottom first, so the consumer resumes last and finds its children running again; a level whose PID now reads with another start time is skipped, because that PID is another process's. The time between that read and the SIGCONT stays open as before a kill, so a replacement process that is itself stopped would be resumed by it.
    /**
     * @param list<RecordedProcess> $stopped
     */
    private function resume(array $stopped): void
    {
        foreach (array_reverse($stopped) as $level) {
            if (($this->entryOf)($level->pid)?->start === $level->started) {
                ($this->send)($level->pid, SIGCONT);
            }
        }
    }

    private function readsAsStopped(RecordedProcess $level): bool
    {
        $until = $this->now() + self::STOP_WAIT_SECONDS;

        while (true) {
            // Before the read, so that a process stopped while this one was not scheduled past the deadline is still read once more.
            $late = $this->now() >= $until;
            $entry = ($this->entryOf)($level->pid);

            if ($level->isStoppedIn($entry)) {
                return true;
            }

            // Another start time shows that the PID went to another process before the stop arrived, because a process keeps its start time for life.
            if ($late || $entry?->start !== $level->started) {
                return $this->refusedAs('not stopped in time', $level, $entry);
            }

            $this->clock->sleep(self::POLL_SECONDS);
        }
    }

    private function now(): float
    {
        return (float) $this->clock->now()->format('U.u');
    }
}
