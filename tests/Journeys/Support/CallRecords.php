<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys\Support;

final readonly class CallRecords
{
    /**
     * @param list<ScriptedCall> $calls
     */
    public function __construct(private array $calls)
    {
    }

    public static function in(ScriptDirectory $scripts): self
    {
        return new self($scripts->calls());
    }

    public function count(): int
    {
        return count($this->calls);
    }

    // An unended call keeps running because its end may only be missing, and a call starting when another ends is no overlap because the second needed the first to be done.
    public function mostAtOnce(): int
    {
        $moments = [];

        foreach ($this->calls as $call) {
            $moments[] = [$call->startedAt, 1];
            $moments[] = [$call->endedAt ?? INF, -1];
        }

        usort($moments, static fn (array $one, array $other): int => [$one[0], $one[1]] <=> [$other[0], $other[1]]);
        $running = 0;
        $most = 0;

        foreach ($moments as [, $change]) {
            $running += $change;
            $most = max($most, $running);
        }

        return $most;
    }

    public function processes(): int
    {
        $processes = [];

        foreach ($this->calls as $call) {
            $processes[$call->pid.':'.$call->processStart] = true;
        }

        return count($processes);
    }
}
