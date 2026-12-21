<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\RunReviewRound;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Symfony\Component\Clock\ClockInterface;

// Runs the test's step at its first reading, which in a recovery is the due check between reading the newest round and claiming it, so a test forces a round opening into exactly that gap.
final class ClockThatOpensARoundWhenFirstRead implements ClockInterface
{
    /**
     * @param Closure(): mixed $step
     */
    public function __construct(
        private readonly ClockInterface $clock,
        private ?Closure $step,
    ) {
    }

    public function now(): DateTimeImmutable
    {
        $step = $this->step;
        $this->step = null;

        if ($step instanceof Closure) {
            $step();
        }

        return $this->clock->now();
    }

    public function sleep(float|int $seconds): void
    {
        $this->clock->sleep($seconds);
    }

    public function withTimeZone(DateTimeZone|string $timezone): static
    {
        return new self($this->clock->withTimeZone($timezone), $this->step);
    }
}
