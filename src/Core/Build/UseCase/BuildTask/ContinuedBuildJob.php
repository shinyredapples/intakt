<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\BuildTask;

use Intakt\Core\Ai\Contract\AccountLogin;
use Intakt\Core\Build\UseCase\RunBuildJob\BuildJob;
use Intakt\Core\Build\UseCase\RunBuildJob\BuildJobOutcome;
use Intakt\Core\Build\UseCase\RunBuildJob\RunBuildJob;
use Symfony\Component\Clock\ClockInterface;

// The one build job step of a run, on as many accounts as it takes, because a limit is the account's and not the task's: docs/design/05-architecture/06-budget-and-model-planner.md#a-limit-never-loses-work
final readonly class ContinuedBuildJob
{
    // Bounded, because accounts whose limits end within seconds would otherwise pass one build around for good.
    public const int MOST_HAND_OFFS = 5;

    public function __construct(
        private RunBuildJob $builds,
        private StoppedWork $work,
        private KeptHandOffs $handOffs,
        private NextBuildAccount $accounts,
        private WeeklyShareOfBuild $weeklyShares,
        private ClockInterface $clock,
    ) {
    }

    // The last session's outcome with the usage of all of them, because the run records one build job row and the per-task total counts from it.
    public function outcomeOf(BuildTaskRequest $request, BuildRun $run, BuildJob $job): BuildJobOutcome
    {
        $job = $job->continuing($this->handOffs->of($run));
        $week = $this->weeklyShares->startOf($job);
        $spent = null;

        for ($handOffs = 0;; ++$handOffs) {
            $startedAt = $this->clock->now()->getTimestamp();
            $outcome = $this->session($request, $run, $job);
            $next = $handOffs < self::MOST_HAND_OFFS ? $this->nextAfter($outcome) : null;

            if (!$next instanceof AccountLogin) {
                $this->weeklyShares->record($week, $outcome);

                return $outcome->includingUsage($spent);
            }

            // No sample of a build that moved, because each account spent only a part of it and the median must say what a whole build takes.
            $week = null;
            $spent = $outcome->includingUsage($spent)->usage;
            $job = $job->after($outcome, $this->clock->now()->getTimestamp() - $startedAt)->continuedBy($next, $this->handOffs->of($run));
        }
    }

    private function session(BuildTaskRequest $request, BuildRun $run, BuildJob $job): BuildJobOutcome
    {
        $outcome = $this->builds->run($job);
        $this->accounts->coolDown($outcome);

        if ($outcome->built()) {
            $this->handOffs->drop($run);
        }

        if (!$outcome->stoppedAtALimit()) {
            return $outcome;
        }

        $stopped = $this->work->pushedOf($request, $outcome);
        $this->handOffs->keep($run, $request->branch, $stopped);

        return $stopped;
    }

    private function nextAfter(BuildJobOutcome $ended): ?AccountLogin
    {
        return $ended->login instanceof AccountLogin && $ended->canBeHandedOn() ? $this->accounts->after($ended->login) : null;
    }
}
