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
    private const string SESSION_STOPPED = '/^claude stopped by the orchestrator, its commits are kept$/m';

    private BuildWatch $watch;

    private ?BuildStopCause $cause = null;

    private bool $signalled = false;

    public function __construct(
        private readonly BuildJob $job,
        BuildLimits $limits,
        private readonly BuildStopRule $rule,
        private readonly RecordedBuildStops $stops,
        private readonly IsolatedSessionLog $sessionLog,
        private readonly BuildJobObserver $observer,
    ) {
        // Started with the job, so a build that never shows progress is idle from its start, and the ceiling and the per-task total count the job's time on the orchestrator's clock from here.
        $this->watch = $rule->startWatching($limits, new BuildProgress(0, $job->earlier->tokens, '', [], false), $job->earlier);
    }

    // The first cause is kept, because the session is signalled at that look and a later look must not rename why it was stopped; an output the runner refuses shows nothing new and no check running, so the limits on the clock still hold and nothing the builder spoiled, not even a check it reported running before, keeps it going.
    public function shouldWindDown(?JobOutput $soFar): bool
    {
        $this->watch = $this->rule->observe($this->watch, $soFar instanceof JobOutput ? $this->progressIn($soFar) : $this->nothingNew());
        $this->cause ??= $this->rule->stopCause($this->watch);

        return $this->cause instanceof BuildStopCause;
    }

    // Only noted, because a job that ended by itself between the look and the signal was not stopped.
    public function signalled(): void
    {
        $this->signalled = true;
    }

    // Recorded only when both hold, because neither the engine's answer nor the job's output alone proves that a session was stopped: the engine takes the signal during the hand-back too, and the builder can write the log line.
    public function recordTheStopShownIn(JobOutput $ended): void
    {
        if ($this->cause instanceof BuildStopCause && $this->signalled && 1 === preg_match(self::SESSION_STOPPED, $ended->contents(RunBuildJob::LOG) ?? '')) {
            $this->stops->record($this->job, $this->cause);
        }
    }

    private function progressIn(JobOutput $soFar): BuildProgress
    {
        $usage = $this->sessionLog->usageIn($soFar->contents(RunBuildJob::USAGE) ?? '');
        $tokens = $usage->usage?->total() ?? 0;

        return $this->observer->observeRunning($soFar, $usage, $this->watch->latest->contentFingerprint)->progress($tokens, $this->job->earlier->tokens + $tokens);
    }

    private function nothingNew(): BuildProgress
    {
        $latest = $this->watch->latest;

        return new BuildProgress($latest->tokensUsed, $latest->taskTokensUsed, $latest->contentFingerprint, $latest->failingTests, false);
    }
}
