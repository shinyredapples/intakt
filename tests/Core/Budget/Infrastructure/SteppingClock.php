<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Budget\Infrastructure;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Symfony\Component\Clock\ClockInterface;

// Moves only when the deploy claim sleeps, because the test must reach the wait's deadline exactly, and gives the other holder's lock back once it moved far enough.
final class SteppingClock implements ClockInterface
{
    private int $slept = 0;

    /**
     * @param Closure(): void $giveTheLockBack
     */
    public function __construct(
        private readonly int $releaseAfter,
        private readonly Closure $giveTheLockBack,
        // Models a scheduler pause, so one long first sleep overshoots the deadline and the claim has to take its final attempt after it.
        private readonly ?int $firstSleepMicroseconds = null,
    ) {
    }

    public function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-12-11 08:00:00', new DateTimeZone('UTC'))->modify(sprintf('+%d microseconds', $this->slept));
    }

    public function sleep(float|int $seconds): void
    {
        $this->slept += (null !== $this->firstSleepMicroseconds && 0 === $this->slept) ? $this->firstSleepMicroseconds : (int) round($seconds * 1_000_000);

        if ($this->slept >= $this->releaseAfter) {
            ($this->giveTheLockBack)();
        }
    }

    public function withTimeZone(DateTimeZone|string $timezone): static
    {
        return $this;
    }

    public function sleptMicroseconds(): int
    {
        return $this->slept;
    }
}
