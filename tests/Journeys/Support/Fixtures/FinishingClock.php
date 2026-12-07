<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys\Support\Fixtures;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;

// Runs the given work once a sleep reaches the given moment, because in a journey a worker of another process finishes its message while the journey waits, which one test process cannot do.
final class FinishingClock implements ClockInterface
{
    private bool $finished = false;

    public function __construct(
        private readonly MockClock $clock,
        private readonly float $finishAt,
        private readonly Closure $finish,
    ) {
    }

    public function now(): DateTimeImmutable
    {
        return $this->clock->now();
    }

    public function sleep(float|int $seconds): void
    {
        $this->clock->sleep($seconds);

        if (!$this->finished && (float) $this->clock->now()->format('U.u') >= $this->finishAt) {
            $this->finished = true;
            ($this->finish)();
        }
    }

    public function withTimeZone(DateTimeZone|string $timezone): static
    {
        return $this;
    }
}
