<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Platform;

use DateTimeZone;
use RuntimeException;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\DatePoint;

// Kills its process at the first reading, because a consumer killed right after it created its lock file must be killed at a point the code under test reaches on its own.
final readonly class ClockThatKillsItsProcess implements ClockInterface
{
    public function now(): DatePoint
    {
        posix_kill(posix_getpid(), SIGKILL);

        throw new RuntimeException('The process outlived its SIGKILL.');
    }

    public function sleep(float|int $seconds): void
    {
    }

    public function withTimeZone(DateTimeZone|string $timezone): static
    {
        return $this;
    }
}
