<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Budget;

use DateTimeImmutable;
use DateTimeZone;
use Override;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;

// Moves on a millisecond before every read, so one decision sees the clock pass a whole second it started on.
final readonly class ClockTickingAMillisecondPerRead implements ClockInterface
{
    public function __construct(
        private MockClock $clock,
    ) {
    }

    #[Override]
    public function now(): DateTimeImmutable
    {
        $this->clock->modify('+1 millisecond');

        return $this->clock->now();
    }

    #[Override]
    public function sleep(float|int $seconds): void
    {
        $this->clock->sleep($seconds);
    }

    #[Override]
    public function withTimeZone(DateTimeZone|string $timezone): static
    {
        return $this;
    }
}
