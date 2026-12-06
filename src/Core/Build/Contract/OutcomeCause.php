<?php

declare(strict_types=1);

namespace Intakt\Core\Build\Contract;

use Intakt\Core\Build\Domain\BuildStopCause;

// Why a build outcome that is not a merge happened, recorded in the row of the outcome: build_step_ended for the build steps, task_needs_person for the rework run limit and owner_asked for protected paths.
enum OutcomeCause: string
{
    case ReviewCycles = 'review_cycles';
    case ProtectedPaths = 'protected_paths';
    case NoProgress = 'no_progress';
    case Ceiling = 'ceiling';
    case FailedChecks = 'failed_checks';
    case Conflict = 'conflict';
    case Question = 'question';

    public static function ofStop(BuildStopCause $stop): self
    {
        return match ($stop) {
            BuildStopCause::NoProgress => self::NoProgress,
            BuildStopCause::RunawayCeiling, BuildStopCause::PerTaskTotal => self::Ceiling,
        };
    }
}
