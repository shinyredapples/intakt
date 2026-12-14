<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Platform;

use DateTimeImmutable;
use DateTimeZone;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;

// A wall clock that, once armed, suspends the process right after its next reading: both clocks move on after the answer, so a test forces a pause between a decision on that reading and the next step.
final class WallClockSuspendedAfterItsNextRead implements ClockInterface
{
    private bool $armed = false;

    public function __construct(
        private readonly MockClock $wall,
        private readonly MockClock $monotonic,
        private readonly int $pause,
    ) {
    }

    public function arm(): void
    {
        $this->armed = true;
    }

    public function now(): DateTimeImmutable
    {
        $now = $this->wall->now();

        if ($this->armed) {
            $this->armed = false;
            $this->sleep($this->pause);
        }

        return $now;
    }

    public function sleep(float|int $seconds): void
    {
        $this->wall->sleep($seconds);
        $this->monotonic->sleep($seconds);
    }

    public function withTimeZone(DateTimeZone|string $timezone): static
    {
        return new self($this->wall->withTimeZone($timezone), $this->monotonic, $this->pause);
    }
}
