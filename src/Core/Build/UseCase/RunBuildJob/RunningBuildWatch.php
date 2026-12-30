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
    // build.sh's own line, logged only when its trap ended a session that still ran, because the engine also takes the signal during the hand-back, after the session ended by itself.
    private const string SESSION_STOPPED = '/^(?:claude|codex) stopped by the orchestrator, its commits are kept$/m';

    private BuildWatch $watch;

    private bool $signalled = false;

    private ?BuildStopCause $cause = null;

    public function __construct(
        private readonly BuildJob $job,
        BuildLimits $limits,
        private readonly BuildStopRule $rule,
        private readonly RecordedBuildStops $stops,
        private readonly IsolatedSessionLog $sessionLog,
        private readonly BuildJobObserver $observer,
    ) {
        // Started with the job, so a build that never shows progress is idle from its start and its own time toward the ceiling and the per-task total starts on the orchestrator's clock.
        $this->watch = $rule->startWatching($limits, new BuildProgress(0, '', [], false), $job->earlier);
    }

    public function shouldWindDown(JobOutput $soFar): bool
    {
        $this->watch = $this->rule->observe($this->watch, $this->progressIn($soFar));

        return $this->stopsHere();
    }

    // The clock limits still apply to a look whose output was refused, so the builder's refusal can only bring a stop forward.
    public function shouldWindDownSeeingNothing(): bool
    {
        $this->watch = $this->rule->observeNothing($this->watch);

        return $this->stopsHere();
    }

    // Only noted, because a job that ended by itself between the look and the signal was not stopped.
    public function signalled(): void
    {
        $this->signalled = true;
    }

    // Recorded only when both hold, because neither the engine's answer nor the job's output alone proves that a session was stopped: the engine takes the signal during the hand-back too, and the builder can write the log line.
    public function recordTheStopShownIn(JobOutput $ended): void
    {
        if ($this->signalled && $this->cause instanceof BuildStopCause && 1 === preg_match(self::SESSION_STOPPED, $ended->contents(RunBuildJob::LOG) ?? '')) {
            $this->stops->record($this->job, $this->cause);
        }
    }

    private function progressIn(JobOutput $soFar): BuildProgress
    {
        $usage = $this->sessionLog->usageIn($soFar->contents(RunBuildJob::USAGE) ?? '');
        $tokens = $usage->usage?->total() ?? 0;

        return $this->observer->observeRunning($soFar, $usage, $this->watch->latest->contentFingerprint)->progress($tokens);
    }

    // The first cause found is kept, because the look that asked to wind down is the one the signal answers.
    private function stopsHere(): bool
    {
        $this->cause ??= $this->rule->stopCause($this->watch);

        return $this->cause instanceof BuildStopCause;
    }
}
