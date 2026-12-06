<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys\Support;

use Closure;
use Symfony\Component\Clock\ClockInterface;

// Ends a concurrent consumer as Docker ends a container once the entrypoint's grace is over, because a journey must show what such an end leaves on the transport: the consumer is stopped first and never runs again, so it cannot settle the messages of the workers killed under it, then each recorded worker is killed and the consumer last.
final class ContainerEnd
{
    // A second, as killWorker() waits for each level, because a stop lands within milliseconds even on a busy machine.
    private const float STOP_WAIT_SECONDS = 1.0;

    private const float POLL_SECONDS = 0.05;

    private string $refusal = '';

    /**
     * @param Closure(int): ?ProcessEntry $entryOf
     * @param Closure(int, int): bool     $send
     */
    public function __construct(
        private readonly ConsumerProcess $consumer,
        private readonly ClockInterface $clock,
        private readonly Closure $entryOf,
        private readonly Closure $send = posix_kill(...),
    ) {
    }

    // False, with the consumer resumed so that a later signal still ends it, when a step cannot be done; refusal() names the step.
    /**
     * @param list<RecordedProcess> $workers
     */
    public function killedWithItsWorkers(array $workers): bool
    {
        $consumer = $this->recordedConsumer();
        $killed = $consumer instanceof RecordedProcess
            && $this->stoppedForGood($consumer)
            && array_all($workers, $this->killed(...))
            && $this->killedLast($consumer);

        if (!$killed && $consumer instanceof RecordedProcess && $this->stillTheConsumer($consumer)) {
            ($this->send)($consumer->pid, SIGCONT);
        }

        return $killed;
    }

    // The worker check asks Process, which reaps a consumer killed from outside while stopped, so its PID may since belong to another process. The time between this read and the signal stays open, as before every kill of killWorker().
    private function stillTheConsumer(RecordedProcess $consumer): bool
    {
        return ($this->entryOf)($consumer->pid)?->start === $consumer->started;
    }

    public function refusal(): string
    {
        return $this->refusal;
    }

    private function recordedConsumer(): ?RecordedProcess
    {
        $pid = $this->consumer->pid();
        $entry = null === $pid ? null : ($this->entryOf)($pid);

        if (null === $pid || null === $entry) {
            $this->refusal = 'the consumer has ended';

            return null;
        }

        return new RecordedProcess($pid, $entry->start);
    }

    private function stoppedForGood(RecordedProcess $consumer): bool
    {
        if (!($this->send)($consumer->pid, SIGSTOP)) {
            $this->refusal = 'SIGSTOP not sent to the consumer';

            return false;
        }

        $until = $this->now() + self::STOP_WAIT_SECONDS;

        while (true) {
            // Before the read, so that a consumer stopped while this process was not scheduled past the deadline is still read once more.
            $late = $this->now() >= $until;

            if ($consumer->isStoppedIn(($this->entryOf)($consumer->pid))) {
                return true;
            }

            if ($late) {
                $this->refusal = 'the consumer did not read as stopped within a second';

                return false;
            }

            $this->clock->sleep(self::POLL_SECONDS);
        }
    }

    // Through killWorker(), which finds the consumer already stopped and so neither stops nor resumes it.
    private function killed(RecordedProcess $worker): bool
    {
        $killed = $this->consumer->killWorker($worker->pid, $worker->started);
        $this->refusal = $this->consumer->killRefusal();

        return $killed;
    }

    private function killedLast(RecordedProcess $consumer): bool
    {
        if (!$this->stillTheConsumer($consumer)) {
            $this->refusal = 'the consumer PID reads with another start time';

            return false;
        }

        $killed = ($this->send)($consumer->pid, SIGKILL);
        $this->refusal = $killed ? '' : 'SIGKILL not sent to the consumer';

        return $killed;
    }

    private function now(): float
    {
        return (float) $this->clock->now()->format('U.u');
    }
}
