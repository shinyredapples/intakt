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
    // The content fingerprint (empty while the branch holds no change of content) and whether a command of the session runs, one line each.
    private const string PROGRESS_REPORT = '/\A((?:[0-9a-f]{40}|[0-9a-f]{64})?)\n(running|idle)\n\z/';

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

    // From the report build.sh keeps while the session runs, because the bundle exists only once the session ended; no failing tests, because the session's test results never reach the output.
    // A report that is missing or not in its exact form shows no content and no command running, so a builder that breaks it only makes its own build look idle.
    #[NoDiscard]
    public function observeRunning(JobOutput $soFar, SessionUsage $usage): BuildObservation
    {
        $matched = 1 === preg_match(self::PROGRESS_REPORT, $soFar->contents(RunBuildJob::PROGRESS) ?? '', $report);

        return new BuildObservation(
            new TrustedBuildFigures($this->clock->now()),
            new UntrustedBuildFigures($usage, $matched ? $report[1] : '', [], $matched && 'running' === $report[2]),
        );
    }
}
