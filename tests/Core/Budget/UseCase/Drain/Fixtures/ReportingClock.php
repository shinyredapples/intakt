<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Budget\UseCase\Drain\Fixtures;

use DateTimeImmutable;
use DateTimeZone;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\MonotonicClock;

// Reports its first sleep, which only a lock held by another process causes, so the test knows the deploy is inside its wait. When manual, it then stops until told on stdin that the lock was given back and keeps a time that only its sleeps advance, so no scheduler delay can spend the two seconds.
final class ReportingClock implements ClockInterface
{
    private bool $reported = false;

    private int $elapsedMicroseconds = 0;

    private readonly MonotonicClock $clock;

    private readonly DateTimeImmutable $start;

    public function __construct(private readonly bool $manual)
    {
        $this->clock = new MonotonicClock();
        $this->start = $this->clock->now();
    }

    public function now(): DateTimeImmutable
    {
        if (!$this->manual) {
            return $this->clock->now();
        }

        return $this->start->modify(sprintf('+%d microseconds', $this->elapsedMicroseconds));
    }

    public function sleep(float|int $seconds): void
    {
        if (!$this->reported) {
            $this->reported = true;
            echo "waiting\n";

            if ($this->manual) {
                fgets(STDIN);
            }
        }

        if ($this->manual) {
            $this->elapsedMicroseconds += (int) round($seconds * 1_000_000);

            return;
        }

        $this->clock->sleep($seconds);
    }

    public function withTimeZone(DateTimeZone|string $timezone): static
    {
        return $this;
    }
}
