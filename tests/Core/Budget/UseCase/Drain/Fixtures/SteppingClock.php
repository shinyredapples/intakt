<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Budget\UseCase\Drain\Fixtures;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;

// Each sleep moves a mock time on by the seconds asked while the test waits a tenth of them for real, so the deploy's ten seconds for processes to end on SIGTERM take one second and a process still gets the time to die. The hook runs after every sleep, so a test acts at a point of the run it chooses instead of at a moment.
final readonly class SteppingClock implements ClockInterface
{
    private MockClock $time;

    /**
     * @param Closure(MockClock): void $afterSleep
     */
    public function __construct(private Closure $afterSleep)
    {
        $this->time = new MockClock();
    }

    public function now(): DateTimeImmutable
    {
        return $this->time->now();
    }

    public function sleep(float|int $seconds): void
    {
        $this->time->sleep($seconds);
        usleep((int) round($seconds * 100_000));
        ($this->afterSleep)($this->time);
    }

    public function withTimeZone(DateTimeZone|string $timezone): static
    {
        return $this;
    }
}
