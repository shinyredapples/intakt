<?php

declare(strict_types=1);

namespace Intakt\Core\Build\Domain;

use Intakt\Core\Build\Contract\OutcomeCause;

// Why a build over its allowance was stopped, so the limits can be tuned from the recorded causes (docs/design/05-architecture/06-budget-and-model-planner.md, "Allowance per task").
enum BuildStopCause: string
{
    case NoProgress = 'no_progress';
    case RunawayCeiling = 'runaway_ceiling';
    case PerTaskTotal = 'per_task_total';

    // Both limits count as the ceiling, because the outcome's cause names what ended the task, and the stop cause beside it keeps which limit it was.
    public function outcomeCause(): OutcomeCause
    {
        return match ($this) {
            self::NoProgress => OutcomeCause::NoProgress,
            self::RunawayCeiling, self::PerTaskTotal => OutcomeCause::Ceiling,
        };
    }
}
