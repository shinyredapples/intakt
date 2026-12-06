<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys\Support\Fixtures;

use DateTimeImmutable;
use DateTimeZone;
use Intakt\Tests\Journeys\Support\ScriptDirectory;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;

// Releases the script directory once a sleep reaches the given moment, because in a journey another process releases it while the held call sleeps, which one test process cannot do.
final readonly class ReleasingClock implements ClockInterface
{
    public function __construct(
        private MockClock $clock,
        private ScriptDirectory $scripts,
        private float $releaseAt,
    ) {
    }

    public function now(): DateTimeImmutable
    {
        return $this->clock->now();
    }

    public function sleep(float|int $seconds): void
    {
        $this->clock->sleep($seconds);

        if ((float) $this->clock->now()->format('U.u') >= $this->releaseAt) {
            $this->scripts->release();
        }
    }

    public function withTimeZone(DateTimeZone|string $timezone): static
    {
        return $this;
    }
}
