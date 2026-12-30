<?php

declare(strict_types=1);

namespace Intakt\Core\Build\Contract;

use Intakt\Core\Build\Domain\BuildStopCause;

// One home for the cause strings, because three producers write them into three row kinds (build_step_ended, task_needs_person, owner_asked) and a reader must see the same value in each.
enum OutcomeCause: string
{
    case ReviewCycles = 'review_cycles';
    case ProtectedPaths = 'protected_paths';
    case DependencyBot = 'dependency_bot';
    case DependencyChange = 'dependency_change';
    case NoProgress = 'no_progress';
    case Ceiling = 'ceiling';
    case FailedChecks = 'failed_checks';
    case Conflict = 'conflict';
    case Question = 'question';
    case ReviewBudget = 'review_budget';
    case SplitTier = 'split_tier';
    case BlockerMerge = 'blocker_merge';

    public static function ofStop(BuildStopCause $stop): self
    {
        return match ($stop) {
            BuildStopCause::NoProgress, BuildStopCause::RepeatedCommand, BuildStopCause::RepeatedError, BuildStopCause::AlternatingActions => self::NoProgress,
            BuildStopCause::RunawayCeiling, BuildStopCause::PerTaskTotal => self::Ceiling,
        };
    }
}
