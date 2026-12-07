<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Ai\Infrastructure;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Override;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;

// Runs one step right after the next read, so a test can put a wait read between a writer's clock read and its save.
final class ClockWithAStepAfterARead implements ClockInterface
{
    private ?Closure $step = null;

    public function __construct(
        private readonly MockClock $clock,
    ) {
    }

    public function runAfterTheNextRead(Closure $step): void
    {
        $this->step = $step;
    }

    #[Override]
    public function now(): DateTimeImmutable
    {
        $now = $this->clock->now();
        $step = $this->step;
        $this->step = null;
        $step?->__invoke();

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
