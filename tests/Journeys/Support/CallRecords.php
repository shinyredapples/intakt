<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys\Support;

use Symfony\Component\Clock\MonotonicClock;

// Read back through ScriptDirectory, the writer of the records, because the calls ran in the consumer's worker processes and not in the journey's own.
final readonly class CallRecords
{
    /**
     * @param list<ScriptedCall> $calls
     */
    private function __construct(public array $calls)
    {
    }

    public static function in(string $directory): self
    {
        return new self(new ScriptDirectory($directory, new MonotonicClock())->calls());
    }

    public function started(): int
    {
        return count($this->calls);
    }

    public function ended(): int
    {
        return count(array_filter($this->calls, static fn (ScriptedCall $call): bool => null !== $call->endedAt));
    }

    // A call without an end counts as running to the end, because a held call that never ended still overlapped everything after its start.
    public function mostAtOnce(): int
    {
        $moments = [];

        foreach ($this->calls as $call) {
            $moments[] = [$call->startedAt, 1];
            $moments[] = [$call->endedAt ?? INF, -1];
        }

        // An end sorts before a start at the same moment, so a call that began as another ended never counts as overlapping it.
        usort($moments, static fn (array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
        $running = 0;
        $most = 0;

        foreach ($moments as [, $change]) {
            $running += $change;
            $most = max($most, $running);
        }

        return $most;
    }

    /**
     * @return list<int>
     */
    public function processes(): array
    {
        return array_values(array_unique(array_map(static fn (ScriptedCall $call): int => $call->pid, $this->calls)));
    }

    /**
     * @return list<RecordedProcess>
     */
    public function workers(): array
    {
        $workers = [];

        foreach ($this->calls as $call) {
            $workers[$call->pid.':'.$call->processStart] = new RecordedProcess($call->pid, $call->processStart);
        }

        return array_values($workers);
    }
}
