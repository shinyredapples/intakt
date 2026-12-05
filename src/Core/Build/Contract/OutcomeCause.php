<?php

declare(strict_types=1);

namespace Intakt\Core\Build\Contract;

// Why an outcome is not a merge, recorded on its ledger row, so the allowances and limits can be tuned from data: docs/design/05-architecture/06-budget-and-model-planner.md
enum OutcomeCause: string
{
    case NoProgress = 'no_progress';
    case Ceiling = 'ceiling';
    case FailedChecks = 'failed_checks';
    case ProtectedPaths = 'protected_paths';
    case ReviewCycles = 'review_cycles';
    case Conflict = 'conflict';
    case Question = 'question';
}
