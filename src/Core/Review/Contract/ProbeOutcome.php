<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

// A failure of the path is an outcome like a run, because a probe step that throws would stop the review it only serves; the output is what bin/probe printed for a run, and the reason otherwise; the seconds are the probe's own run time, which its review's budget is charged.
final readonly class ProbeOutcome
{
    private function __construct(
        public ProbeState $state,
        public ?int $exitCode,
        public string $output,
        public float $seconds,
    ) {
    }

    public static function ran(int $exitCode, string $output, float $seconds = 0.0): self
    {
        return new self(ProbeState::Ran, $exitCode, $output, $seconds);
    }

    public static function timedOut(string $reason, float $seconds): self
    {
        return new self(ProbeState::TimedOut, null, $reason, $seconds);
    }

    public static function outOfBudget(string $reason): self
    {
        return new self(ProbeState::OutOfBudget, null, $reason, 0.0);
    }

    public static function pathBroken(string $reason): self
    {
        return new self(ProbeState::PathBroken, null, $reason, 0.0);
    }

    public static function mainLockFailed(string $reason): self
    {
        return new self(ProbeState::MainLockFailed, null, $reason, 0.0);
    }

    public static function headLockFailed(string $reason): self
    {
        return new self(ProbeState::HeadLockFailed, null, $reason, 0.0);
    }
}
