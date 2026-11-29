<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\RunBuildJob;

use Intakt\Core\Build\Domain\BuildLimits;
use Intakt\Core\Build\Domain\BuildProgress;
use Intakt\Core\Build\Domain\BuildStopCause;
use Intakt\Core\Build\Domain\BuildStopRule;
use Intakt\Core\Build\Domain\BuildWatch;
use Intakt\Core\Job\Contract\JobOutput;
use Intakt\Core\Job\Contract\JobWatcher;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// One for each run and never a service, because it keeps the watch of one build between the runner's looks (docs/design/05-architecture/06-budget-and-model-planner.md, "Allowance per task").
#[Exclude]
final class RunningBuildWatch implements JobWatcher
{
    private BuildWatch $watch;

    public function __construct(
        private readonly BuildJob $job,
        BuildLimits $limits,
        private readonly BuildStopRule $rule,
        private readonly RecordedBuildStops $stops,
        private readonly IsolatedSessionLog $sessionLog,
        private readonly BuildJobObserver $observer,
    ) {
        // Started with the job, so a build that never shows progress is idle from its start.
        // Only the no-progress stop, because the runaway ceiling and the per-task total may rest only on counts the builder cannot forge, and every count read here is the builder's to write;
        // both are out of reach of any count, so a build past either of them still meets the idle limit instead of a cause the watch would not act on.
        $this->watch = $rule->startWatching(
            new BuildLimits($limits->allowanceTokens, $limits->idleSeconds, PHP_INT_MAX, PHP_INT_MAX),
            new BuildProgress(0, 0, '', [], false),
        );
    }

    public function shouldWindDown(JobOutput $soFar): bool
    {
        $this->watch = $this->rule->observe($this->watch, $this->progressIn($soFar));

        return BuildStopCause::NoProgress === $this->rule->stopCause($this->watch);
    }

    // Recorded only now, because a job that ended by itself between the look and the signal was not stopped.
    public function signalled(): void
    {
        $this->stops->record($this->job, BuildStopCause::NoProgress);
    }

    private function progressIn(JobOutput $soFar): BuildProgress
    {
        $usage = $this->sessionLog->usageIn($soFar->contents(RunBuildJob::USAGE) ?? '');
        $tokens = $usage->usage?->total() ?? 0;

        return $this->observer->observeRunning($soFar, $usage)->progress($tokens, $tokens);
    }
}
