<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Ai\Infrastructure;

use DateTimeImmutable;
use DateTimeZone;
use Override;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;

// Moves on a second after every read once it ticks, so two reads in one decision never see the same time.
final class TickingClock implements ClockInterface
{
    public bool $ticks = false;

    public function __construct(
        private readonly MockClock $clock,
    ) {
    }

    #[Override]
    public function now(): DateTimeImmutable
    {
        $now = $this->clock->now();
        if ($this->ticks) {
            $this->clock->sleep(1);
        }

        return $now;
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
