<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

use InvalidArgumentException;

// What one review may still spend on probes, runs and seconds of probe time, so its probes together cannot hold the review past it; the install before a run has its own limit and is not counted, because it is the path's cost, not the probe's.
final readonly class ProbeBudget
{
    private const int RUNS_PER_REVIEW = 10;

    private const int SECONDS_PER_REVIEW = 300;

    public function __construct(
        public int $runs,
        public int $seconds,
    ) {
        if ($runs < 0 || $seconds < 0) {
            throw new InvalidArgumentException(sprintf('A probe budget of %d runs and %d seconds is negative.', $runs, $seconds));
        }
    }

    public static function forOneReview(): self
    {
        return new self(self::RUNS_PER_REVIEW, self::SECONDS_PER_REVIEW);
    }

    public function allowsARun(): bool
    {
        return 0 < $this->runs && 0 < $this->seconds;
    }

    // One wording for the sandbox's refusal and the review job's, so the reviewer reads the same reason from either.
    public function spent(): string
    {
        return sprintf('The review\'s probe budget is spent (%d runs and %d seconds left).', $this->runs, $this->seconds);
    }

    // The smaller of the run's own limit and what is left, so the last run of a review ends when the budget does.
    public function limitFor(int $ownSeconds): int
    {
        return min($ownSeconds, $this->seconds);
    }

    // Rounded up, so many short runs cannot together spend more than the budget holds.
    public function after(ProbeOutcome $outcome): self
    {
        return new self(max(0, $this->runs - 1), max(0, $this->seconds - (int) ceil($outcome->seconds)));
    }
}
