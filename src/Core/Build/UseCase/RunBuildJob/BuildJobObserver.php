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
    // In the exact form build.sh writes, because anything else is the builder's: the content fingerprint, empty while the branch changes no content, then whether a command of the session runs.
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

    // From build.sh's report, because the bundle exists only once the session ended; a missing or malformed report shows the last fingerprint and no command, so it is nothing new: breaking the report only makes the build look idle.
    #[NoDiscard]
    public function observeRunning(JobOutput $soFar, SessionUsage $usage, string $lastFingerprint): BuildObservation
    {
        $matched = 1 === preg_match(self::PROGRESS_REPORT, $soFar->contents(RunBuildJob::PROGRESS) ?? '', $report);

        return new BuildObservation(
            new TrustedBuildFigures($this->clock->now()),
            new UntrustedBuildFigures($usage, $matched ? $report[1] : $lastFingerprint, [], $matched && 'running' === $report[2]),
        );
    }
}
