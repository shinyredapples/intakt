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
    private const string TIP = '/^(?:[0-9a-f]{40}|[0-9a-f]{64}) \S+$/';

    public function __construct(private ClockInterface $clock)
    {
    }

    // The usage as IsolatedSessionLog read it from usage.log, because that reader already bounds the log's size, its memory and its sums.
    #[NoDiscard]
    public function observe(JobOutput $output, SessionUsage $usage): BuildObservation
    {
        return new BuildObservation(
            new TrustedBuildFigures($this->clock->now()),
            // No failing tests and no running check, because the job has ended and its output names neither.
            new UntrustedBuildFigures($usage, $this->contentOf($output->contents(RunBuildJob::BUNDLE)), [], false),
        );
    }

    // The tips the bundle names, because the commits' content can only be read with git, which the hand-back check runs on the bundle later.
    private function contentOf(?string $bundle): string
    {
        $header = explode("\n\n", $bundle ?? '', 2)[0];
        $tips = array_values(array_filter(explode("\n", $header), static fn (string $line): bool => 1 === preg_match(self::TIP, $line)));

        if ([] === $tips) {
            return '';
        }

        sort($tips, SORT_STRING);

        return hash('sha256', implode("\n", $tips));
    }
}
