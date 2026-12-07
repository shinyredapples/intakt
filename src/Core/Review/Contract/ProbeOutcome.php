<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

// A failure of the path is an outcome like a run, because a probe step that throws would stop the review it only serves; the output is what bin/probe printed for a run, and the reason otherwise.
final readonly class ProbeOutcome
{
    private function __construct(
        public ProbeState $state,
        public ?int $exitCode,
        public string $output,
    ) {
    }

    public static function ran(int $exitCode, string $output): self
    {
        return new self(ProbeState::Ran, $exitCode, $output);
    }

    public static function pathBroken(string $reason): self
    {
        return new self(ProbeState::PathBroken, null, $reason);
    }

    public static function mainLockFailed(string $reason): self
    {
        return new self(ProbeState::MainLockFailed, null, $reason);
    }

    public static function headLockFailed(string $reason): self
    {
        return new self(ProbeState::HeadLockFailed, null, $reason);
    }
}
