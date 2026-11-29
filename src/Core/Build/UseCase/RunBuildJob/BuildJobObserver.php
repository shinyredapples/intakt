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

// Reads the figures from the job's output, because the job runner hands nothing back before the job ends: the session's failing tests and running checks never reach that output.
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
}
