<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys\Support\Fixtures;

use Intakt\Tests\Journeys\Support\ProcessEntry;
use Symfony\Component\Clock\MockClock;

// A process table that signals change on a mock clock, because the orders a kill must survive (a stop that lands late, a PID reused between two signals) cannot be forced on real processes.
final class ProcessTable
{
    /** @var array<int, ProcessEntry> */
    private array $entries = [];

    /** @var array<int, float> */
    private array $stoppedAt = [];

    /** @var list<array{int, int, float}> */
    private array $sent = [];

    /** @var array<string, int> */
    private array $reuses = [];

    // One signal per PID whose send fails, because a test forces a single failed send.
    /**
     * @param array<int, int> $failsFor
     */
    public function __construct(
        public readonly MockClock $clock,
        private readonly array $failsFor,
        private readonly float $stopsAfter,
    ) {
    }

    public function add(int $pid, ProcessEntry $entry): void
    {
        $this->entries[$pid] = $entry;
    }

    public function reparent(int $pid, int $parent): void
    {
        $entry = $this->entries[$pid];
        $this->entries[$pid] = new ProcessEntry($parent, $entry->start, $entry->state);
    }

    // The PID goes to a later, running process once the signal is sent, because that is when the system can hand it out again.
    public function reuseAfter(int $pid, int $signal, int $reused): void
    {
        $this->reuses[$pid.':'.$signal] = $reused;
    }

    public function entryOf(int $pid): ?ProcessEntry
    {
        $entry = $this->entries[$pid] ?? null;
        $stoppedAt = $this->stoppedAt[$pid] ?? null;

        // A zombie stays one, because a process killed while stopped reads as Z, not T.
        if (null === $entry || 'Z' === $entry->state || null === $stoppedAt || $this->now() < $stoppedAt + $this->stopsAfter) {
            return $entry;
        }

        return new ProcessEntry($entry->parent, $entry->start, 'T');
    }

    public function send(int $pid, int $signal): bool
    {
        $this->sent[] = [$pid, $signal, $this->now()];

        if (($this->failsFor[$pid] ?? null) === $signal) {
            return false;
        }

        $this->apply($pid, $signal);

        return true;
    }

    /**
     * @return list<array{int, int}>
     */
    public function signals(): array
    {
        return array_map(static fn (array $sent): array => [$sent[0], $sent[1]], $this->sent);
    }

    public function sentAt(int $pid, int $signal): float
    {
        foreach ($this->sent as [$to, $sent, $at]) {
            if ($to === $pid && $sent === $signal) {
                return $at;
            }
        }

        return INF;
    }

    private function now(): float
    {
        return (float) $this->clock->now()->format('U.u');
    }

    private function apply(int $pid, int $signal): void
    {
        $reused = $this->reuses[$pid.':'.$signal] ?? null;

        if (SIGSTOP === $signal) {
            $this->stoppedAt[$pid] = $this->now();
        }

        if (SIGCONT === $signal) {
            unset($this->stoppedAt[$pid]);
        }

        if (null !== $reused) {
            $this->entries[$reused] = new ProcessEntry(1, $this->entries[$reused]->start + 1, 'S');
            unset($this->stoppedAt[$reused]);
        }
    }
}
