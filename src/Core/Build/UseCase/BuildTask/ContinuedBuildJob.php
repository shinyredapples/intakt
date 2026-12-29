<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\BuildTask;

use Intakt\Core\Ai\Contract\AccountLogin;
use Intakt\Core\Build\Contract\HandOff;
use Intakt\Core\Build\UseCase\RunBuildJob\BuildCloneIsNoFolder;
use Intakt\Core\Build\UseCase\RunBuildJob\BuildJob;
use Intakt\Core\Build\UseCase\RunBuildJob\BuildJobEndFailed;
use Intakt\Core\Build\UseCase\RunBuildJob\BuildJobOutcome;
use Intakt\Core\Build\UseCase\RunBuildJob\BuildLoginNotProtected;
use Intakt\Core\Build\UseCase\RunBuildJob\CloneHead;
use Intakt\Core\Build\UseCase\RunBuildJob\RunBuildJob;
use Intakt\Core\Git\Contract\PushedBranch;
use Intakt\Core\Job\Contract\JobRefused;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Filesystem\Exception\IOException;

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
        private CloneHead $clones,
    ) {
    }

    // The last session's outcome with the usage of all of them, because the run records one build job row and the per-task total counts from it.
    public function outcomeOf(BuildTaskRequest $request, BuildRun $run, BuildJob $job): BuildJobOutcome
    {
        // Before the first session, because each push at a limit moves the clone.
        $run = $run->startingAt($this->clones->of($request->directory));
        $job = $job->continuing($this->handOffs->of($run));
        // Of the tier the routing chose, because a later session may run on a stronger one and must not raise what the next one needs.
        $tiers = ContinuationTiers::of($this->builds, $job);
        $week = $this->weeklyShares->startOf($job);
        $startedAt = $this->clock->now()->getTimestamp();
        $session = $this->session($request, $run, $job);
        $outcome = $session;

        for ($handOffs = 1;; ++$handOffs) {
            $handOff = $this->stillStanding($job, $session) ?? $this->keptOf($request, $run, $session);
            $next = $handOffs <= self::MOST_HAND_OFFS ? $this->nextAfter($session, $tiers) : null;

            if (!$next instanceof AccountLogin) {
                $this->weeklyShares->record($week, $outcome);

                return $outcome;
            }

            // No sample of a build that moved, because each account spent only a part of it and the median must say what a whole build takes.
            $week = null;
            $job = $job->after($session, $this->clock->now()->getTimestamp() - $startedAt)->onTier($tiers->tierOf($next))->continuedBy($next, $handOff);
            $startedAt = $this->clock->now()->getTimestamp();

            // The stopped sessions' outcome when the next one cannot run, because their commits are pushed and what they spent must still reach the ledger.
            try {
                $session = $this->session($request, $run, $job);
            } catch (BuildCloneIsNoFolder|BuildLoginNotProtected|JobRefused|IOException|BuildJobEndFailed $failure) {
                return $this->endedBy($failure, $outcome);
            }

            $outcome = $session->includingUsage($outcome->usage)->following($outcome);
        }
    }

    // Not when the job finished, because a finished head that a check or the push refuses leaves the branch where the note says, and the next run goes on from there.
    public function afterThePush(BuildRun $run, PushedBranch|EndedStep|string $push): PushedBranch|EndedStep|string
    {
        if ($push instanceof PushedBranch) {
            $this->handOffs->drop($run);
        }

        return $push;
    }

    private function session(BuildTaskRequest $request, BuildRun $run, BuildJob $job): BuildJobOutcome
    {
        $outcome = $this->ranWithAFreshLoginIfNeeded($request, $run, $job);
        $this->accounts->coolDown($outcome);

        return $outcome->canBeHandedOn() ? $this->work->pushedOf($request, $outcome) : $outcome;
    }

    // Once more only, because a vendor that rejects a token it has just given out means the account and not the token's age.
    private function ranWithAFreshLoginIfNeeded(BuildTaskRequest $request, BuildRun $run, BuildJob $job): BuildJobOutcome
    {
        $startedAt = $this->clock->now()->getTimestamp();
        $rejected = $this->builds->run($job);
        $fresh = $this->accounts->refreshedAfter($rejected);

        // A finished build is kept as it is, because a second session could only replace its work.
        if (!$fresh instanceof AccountLogin || !$rejected->endedUnfinished()) {
            return $rejected;
        }

        // Before the second session, because its outcome takes the place of this one and would take the commits with it.
        $kept = $this->work->pushedOf($request, $rejected);

        if (null !== $kept->notHandedOn) {
            return $kept;
        }

        $handOff = null === $kept->bundle ? $job->brief->handOff : $this->handOffs->keep($run, $request->branch, $kept);

        try {
            $again = $this->builds->run($job->after($kept, $this->clock->now()->getTimestamp() - $startedAt)->continuedBy($fresh, $handOff));
        } catch (BuildCloneIsNoFolder|BuildLoginNotProtected|JobRefused|IOException|BuildJobEndFailed $failure) {
            return $this->endedBy($failure, $kept);
        }

        $this->accounts->takeOutWhenRejectedAgain($again);

        return $again->includingUsage($kept->usage)->onAFreshLogin();
    }

    // Neither written again nor replaced, because a session without a commit left the task where its hand-off says and has less to tell than the one before it.
    private function stillStanding(BuildJob $job, BuildJobOutcome $ended): ?HandOff
    {
        return null === $ended->bundle && $ended->pushedHead === $job->pushedHead ? $job->brief->handOff : null;
    }

    private function keptOf(BuildTaskRequest $request, BuildRun $run, BuildJobOutcome $ended): ?HandOff
    {
        return $ended->stoppedAtALimit() ? $this->handOffs->keep($run, $request->branch, $ended) : null;
    }

    private function nextAfter(BuildJobOutcome $ended, ContinuationTiers $tiers): ?AccountLogin
    {
        return $ended->login instanceof AccountLogin && $ended->canBeHandedOn() ? $this->accounts->after($ended->login, $tiers->providers()) : null;
    }

    private function endedBy(BuildCloneIsNoFolder|BuildLoginNotProtected|JobRefused|IOException|BuildJobEndFailed $failure, BuildJobOutcome $stopped): BuildJobOutcome
    {
        // A job that failed only at its end was given the work, so a change to its model is one the task made.
        $ended = $failure instanceof BuildJobEndFailed ? $stopped->changingTo($failure->model)->stoppedFor($failure->stopCause) : $stopped->stoppedFor(null);

        return $ended->notHandedOn($failure->getMessage());
    }
}
