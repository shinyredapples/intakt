<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\BuildTask;

use Intakt\Core\Build\Contract\OutcomeCause;
use Intakt\Core\Build\Contract\TaskKind;
use Intakt\Core\Git\Contract\Paths;
use Intakt\Core\Git\Contract\RepositoryAttributesRefused;
use Intakt\Core\HandBack\Contract\CheckJob;
use Intakt\Core\HandBack\Contract\CheckJobNotRecorded;
use Intakt\Core\HandBack\Contract\CheckJobOutcome;
use Intakt\Core\HandBack\Contract\CheckJobs;
use Intakt\Core\HandBack\Contract\CheckVerdict;
use Intakt\Core\HandBack\Contract\HandBack;
use Intakt\Core\HandBack\Contract\HandBackBranchRefused;
use Intakt\Core\HandBack\Contract\HandBackNotChecked;
use Intakt\Core\HandBack\Contract\RefusedHandBack;
use Intakt\Core\HandBack\Contract\RegressionRun;
use Intakt\Core\HandBack\Contract\RegressionRuns;
use Intakt\Core\HandBack\Contract\RegressionTests;
use Intakt\Core\Job\Contract\DockerEngineFailed;
use Intakt\Core\Job\Contract\JobEventNotRecorded;
use Intakt\Core\Job\Contract\JobRefused;
use Psr\Log\LoggerInterface;
use Symfony\Component\Filesystem\Exception\IOExceptionInterface;
use Symfony\Component\Process\Exception\ExceptionInterface;
use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;

// The project's check command on the bundle in a check job of its own, because the builder's own run of the checks is never trusted.
final readonly class PrePushCheck
{
    public function __construct(
        private CheckJobs $jobs,
        private HandBackFile $files,
        private RegressionTests $regressionTests,
        private LoggerInterface $logger,
    ) {
    }

    // Fixed text for each way the check fails, never its log, because the log holds what model-written code printed; a bundle that cannot be removed after the check keeps the job's seconds, because that job still ran in full.
    public function resultOf(BuildTaskRequest $request, string $bundle, TaskKind $kind): PrePushResult
    {
        $checked = null;
        $result = $this->files->check($request, $bundle, function (HandBack $handBack) use ($request, $kind, &$checked): PrePushResult {
            return $checked = $this->resultIn($request, $handBack, $kind);
        });

        return $result instanceof PrePushResult ? $result : new PrePushResult($result, null, $checked?->checkSeconds);
    }

    // The regression tests' jobs never add to the check job's seconds, because only the check job is a full check run.
    private function resultIn(BuildTaskRequest $request, HandBack $handBack, TaskKind $kind): PrePushResult
    {
        $outcome = $this->outcomeIn($request, $handBack);

        if ($outcome instanceof PrePushResult) {
            return $outcome;
        }

        if (!$outcome instanceof CheckJobOutcome) {
            return new PrePushResult($outcome, null);
        }

        $failure = $this->failureOfJob($outcome);
        $result = null === $failure ? $this->regressionResult($request, $handBack, $kind) : new PrePushResult($failure, null, cause: $this->causeOfJob($outcome));

        return new PrePushResult($result->failure, $result->runs, $outcome->jobSeconds, $result->cause);
    }

    private function outcomeIn(BuildTaskRequest $request, HandBack $handBack): CheckJobOutcome|PrePushResult|string
    {
        try {
            // The gate's own steps and no path named by the plan, because neither a project's check command nor plan approval is configured yet.
            $outcome = $this->jobs->run(new CheckJob($handBack, $request->image, null, new Paths()));
        } catch (ExceptionInterface $stopped) {
            // Fixed text and never the process's message, because that message names the whole command line.
            return $this->stoppedBy($stopped);
        } catch (CheckJobNotRecorded $failure) {
            return new PrePushResult($failure->getMessage(), null, $failure->jobSeconds);
        } catch (HandBackBranchRefused|HandBackNotChecked|RepositoryAttributesRefused|JobRefused|DockerEngineFailed|JobEventNotRecorded $failure) {
            return $failure->getMessage();
        }

        // A refused bundle judged the head (for example a branch the refreshed mirror shows is no longer a fast-forward), so it fails for failed checks like the hand-back check's refusal.
        return $outcome instanceof RefusedHandBack ? new PrePushResult($outcome->reason(), null, cause: OutcomeCause::FailedChecks) : $outcome;
    }

    private function failureOfJob(CheckJobOutcome $outcome): ?string
    {
        if ($outcome->passed()) {
            return null;
        }

        return null === $outcome->exitCode ? $outcome->verdict->reason() : sprintf('%s (exit code %d)', $outcome->verdict->reason(), $outcome->exitCode);
    }

    // Only a bug whose check passed, so a head that fails the check is not run twice more; only a missing test or a test that passes on the base fails, because the other results are not proof either way.
    private function regressionResult(BuildTaskRequest $request, HandBack $handBack, TaskKind $kind): PrePushResult
    {
        if (TaskKind::Bug !== $kind) {
            return new PrePushResult(null, null);
        }

        try {
            $runs = $this->regressionTests->run(new CheckJob($handBack, $request->image, null, new Paths()));
        } catch (ExceptionInterface|IOExceptionInterface|HandBackBranchRefused|HandBackNotChecked|RepositoryAttributesRefused|JobRefused|DockerEngineFailed|JobEventNotRecorded $failure) {
            // The job's script that cannot be read too: a run that could not happen proves nothing either way, so the verdict stays as the check job gave it.
            $this->logger->warning('The regression tests of a bug head could not run.', ['project' => $request->project, 'exception' => $failure]);

            return new PrePushResult(null, null);
        }

        if ($runs instanceof RegressionRuns) {
            $this->logger->info('The regression tests of a bug head ran.', [
                'project' => $request->project,
                'tests' => [...$runs->tests],
                'base' => $runs->base?->value,
                'head' => $runs->head?->value,
            ]);

            $failure = $this->unprovenBy($runs);

            return null === $failure ? new PrePushResult(null, $runs) : new PrePushResult($failure, null, cause: OutcomeCause::FailedChecks);
        }

        return new PrePushResult(null, null);
    }

    // Only a branch that conflicts with current main is a conflict, because the builder resolves it by merging main rather than by fixing its code; a merge git refused without a conflict, a bundle that did not apply, a job with no result and every other verdict but a pass are failed checks.
    private function causeOfJob(CheckJobOutcome $outcome): OutcomeCause
    {
        return match ($outcome->verdict) {
            CheckVerdict::ConflictsWithMain => OutcomeCause::Conflict,
            default => OutcomeCause::FailedChecks,
        };
    }

    private function unprovenBy(RegressionRuns $runs): ?string
    {
        return match (true) {
            $runs->foundNoTest() => 'the head of a bug adds no regression test',
            RegressionRun::Passed === $runs->base => 'the new test of a bug also passes on the base, so it proves nothing',
            default => null,
        };
    }

    private function stoppedBy(ExceptionInterface $stopped): string
    {
        return match (true) {
            $stopped instanceof ProcessTimedOutException => sprintf('the pre-push check timed out after %s seconds', $stopped->getExceededTimeout()),
            $stopped instanceof ProcessSignaledException => sprintf('the pre-push check was killed by signal %d', $stopped->getSignal()),
            default => 'the pre-push check could not run',
        };
    }
}
