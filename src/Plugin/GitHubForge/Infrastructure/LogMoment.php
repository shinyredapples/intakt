<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

// Apart from DateTimeImmutable, because a log line's moment has seven fractional digits and PHP keeps only six.
#[Exclude]
final readonly class LogMoment
{
    public function __construct(private int $second, private int $nanosecond, private bool $wholeSecond)
    {
    }

    public function isBefore(self $other): bool
    {
        return [$this->second, $this->nanosecond] < [$other->second, $other->nanosecond];
    }

    // A completion given in whole seconds says only which second the step ended in, so every line of that second may still be the step's.
    public function isPast(self $end): bool
    {
        return $end->wholeSecond ? $this->second > $end->second : $end->isBefore($this);
    }

    // A start given in whole seconds says only which second the step began in, so a line of that second may still be the step before's.
    public function sharesTheWholeSecondOf(self $start): bool
    {
        return $start->wholeSecond && $this->second === $start->second;
    }

    public function isExact(): bool
    {
        return !$this->wholeSecond;
    }

    public function isBeforeTheSecondOf(self $other): bool
    {
        return $this->second < $other->second;
    }
}
