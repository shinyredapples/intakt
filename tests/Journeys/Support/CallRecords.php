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

    // Counted at each call's start, where the most at once is always reached: the call itself always counts, even one that ended at the same moment, an unended call keeps running because its end may only be missing, and a call starting when another ends is no overlap because the second needed the first to be done.
    public function mostAtOnce(): int
    {
        $most = 0;

        foreach ($this->calls as $call) {
            $most = max($most, count(array_filter($this->calls, static fn (ScriptedCall $other): bool => $other === $call || ($other->startedAt <= $call->startedAt && ($other->endedAt ?? INF) > $call->startedAt))));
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
