<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\RunBuildJob;

use Intakt\Core\Build\Domain\BuildObservation;
use Intakt\Core\Build\Domain\SessionUsage;
use Intakt\Core\Build\Domain\TrustedBuildFigures;
use Intakt\Core\Build\Domain\UntrustedBuildFigures;
use Intakt\Core\Job\Contract\JobOutput;
use NoDiscard;
use Psr\Clock\ClockInterface;

// Reads the figures from the job's output, at the end and while the job runs, because the output is all a build job hands back: the session's failing tests never reach it.
final readonly class BuildJobObserver
{
    public function __construct(
        private ClockInterface $clock,
        private BundleTrees $trees,
    ) {
    }

    // The usage as IsolatedSessionLog read it from usage.log, because that reader already bounds the log's size, its memory and its sums.
    #[NoDiscard]
    public function observe(JobOutput $output, SessionUsage $usage, string $clone): BuildObservation
    {
        return new BuildObservation(
            new TrustedBuildFigures($this->clock->now()),
            // No failing tests and no running check, because the job has ended and its output names neither.
            new UntrustedBuildFigures($usage, $this->trees->fingerprintOf($output->contents(RunBuildJob::BUNDLE), $clone), [], false),
        );
    }

    // No fingerprint and no failing tests, because the bundle exists only once the session ended and the session's test results never reach the output; a check runs while the builder's check marks it.
    #[NoDiscard]
    public function observeRunning(JobOutput $soFar, SessionUsage $usage): BuildObservation
    {
        return new BuildObservation(
            new TrustedBuildFigures($this->clock->now()),
            new UntrustedBuildFigures($usage, '', [], null !== $soFar->contents(RunBuildJob::CHECK_RUNNING)),
        );
    }
}
