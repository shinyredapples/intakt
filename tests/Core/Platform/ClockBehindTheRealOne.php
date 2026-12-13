<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Platform;

use DateTimeZone;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\DatePoint;
use Symfony\Component\Clock\NativeClock;

// Runs a fixed number of seconds behind the real clock and catches up by its sleeps, because Doctrine writes delivered_at by the real clock and a consumer's touch after that write must read a time at or after it, as it does in production; a MockClock stands still while the real one moves on.
final class ClockBehindTheRealOne implements ClockInterface
{
    public function __construct(private int $behindBy)
    {
    }

    public function now(): DatePoint
    {
        return DatePoint::createFromInterface(new NativeClock('UTC')->now()->modify(sprintf('-%d seconds', $this->behindBy)));
    }

    public function sleep(float|int $seconds): void
    {
        $this->behindBy = max(0, $this->behindBy - (int) $seconds);
    }

    public function withTimeZone(DateTimeZone|string $timezone): static
    {
        return $this;
    }
}
