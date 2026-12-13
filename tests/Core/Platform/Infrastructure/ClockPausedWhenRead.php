<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Platform\Infrastructure;

use DateTimeImmutable;
use DateTimeZone;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;

// A wall clock whose reading suspends the process: both clocks move on before it answers, so a test forces a pause right next to the wall-clock read.
final readonly class ClockPausedWhenRead implements ClockInterface
{
    public function __construct(
        private MockClock $wall,
        private MockClock $monotonic,
        private int $pause,
    ) {
    }

    public function now(): DateTimeImmutable
    {
        $this->wall->sleep($this->pause);
        $this->monotonic->sleep($this->pause);

        return $this->wall->now();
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
