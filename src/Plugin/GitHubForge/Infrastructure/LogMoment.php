<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use DateTimeImmutable;
use DateTimeZone;
use LogicException;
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

    // Only a completion given to the fraction shows where a step's output ended, so only such a one bounds the steps after it.
    public function endsExactlyAfter(?self $end): bool
    {
        return !$this->wholeSecond && (!$end instanceof self || $end->isBefore($this));
    }

    // Whole seconds only, because moments of different runs are compared and GitHub gives a step's moment in whole seconds.
    public function second(): DateTimeImmutable
    {
        $moment = DateTimeImmutable::createFromFormat('U', (string) $this->second, new DateTimeZone('UTC'));

        return false === $moment ? throw new LogicException(sprintf('The second %d is no moment.', $this->second)) : $moment;
    }

    public function isBeforeTheSecondOf(self $other): bool
    {
        return $this->second < $other->second;
    }
}
