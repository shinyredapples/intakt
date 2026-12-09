<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Budget;

use DateTimeZone;
use Override;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\DatePoint;
use Symfony\Component\Clock\MockClock;

// Each read after the first returns a later instant, so a guard that reads the clock twice in one decision mixes two instants and a test sees it.
final class ClockMovingOnEachRead implements ClockInterface
{
    public int $reads = 0;

    public function __construct(
        private readonly MockClock $inner,
        private readonly int $secondsPerRead,
    ) {
    }

    #[Override]
    public function now(): DatePoint
    {
        ++$this->reads;
        $at = $this->inner->now();
        $this->inner->sleep($this->secondsPerRead);

        return $at;
    }

    #[Override]
    public function sleep(float|int $seconds): void
    {
        $this->inner->sleep($seconds);
    }

    #[Override]
    public function withTimeZone(DateTimeZone|string $timezone): static
    {
        return $this;
    }
}
