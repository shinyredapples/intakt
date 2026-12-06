<?php

declare(strict_types=1);

namespace Intakt\Core\Build\Contract;

use Intakt\Core\Build\Domain\BuildStopCause;

// Why a build outcome that is not a merge happened, recorded in its build_step_ended row; only the causes the build steps produce today, because the review and merge paths add theirs when they are built.
enum OutcomeCause: string
{
    case NoProgress = 'no_progress';
    case Ceiling = 'ceiling';
    case FailedChecks = 'failed_checks';
    case Conflict = 'conflict';
    case Question = 'question';

    public static function ofStop(BuildStopCause $stop): self
    {
        return match ($stop) {
            BuildStopCause::NoProgress, BuildStopCause::RepeatedCommand, BuildStopCause::RepeatedError, BuildStopCause::AlternatingActions => self::NoProgress,
            BuildStopCause::RunawayCeiling, BuildStopCause::PerTaskTotal => self::Ceiling,
        };
    }
}
