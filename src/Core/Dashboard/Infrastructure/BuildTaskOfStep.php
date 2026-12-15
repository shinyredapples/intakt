<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Infrastructure;

use Intakt\Core\Build\Contract\BuildStepOutcome;
use Intakt\Core\Dashboard\Domain\BuildTask;

// A task is in flight while its latest step passed short of its run's last step, because a build run stops at its first failed step and ends with its pull request step (a run recorded before that step ends with its push), so either leaves the task at rest (#2732). One rule for the ledger read and the kept state, so the two cannot disagree on it.
final readonly class BuildTaskOfStep
{
    /**
     * @param array{project: string, task: string, outcome: string, final: bool} $step
     */
    public static function of(array $step): BuildTask
    {
        return new BuildTask($step['project'], $step['task'], BuildStepOutcome::Passed->value === $step['outcome'] && !$step['final']);
    }
}
