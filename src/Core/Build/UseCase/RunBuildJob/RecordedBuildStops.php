<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\RunBuildJob;

use Intakt\Core\Build\Domain\BuildStopCause;
use Symfony\Contracts\Service\ResetInterface;

// Shared between the watch of a running build, which records its stop, and RunBuildJob, which reads the cause once the job ended, because the runner hands back only the job's end and output.
final class RecordedBuildStops implements ResetInterface
{
    /** @var array<string, BuildStopCause> */
    private array $causes = [];

    public function record(BuildJob $job, BuildStopCause $cause): void
    {
        $this->causes[$job->jobId()->value] = $cause;
    }

    // Forgotten once read, so a later build of the same branch never inherits an earlier build's stop.
    public function causeFor(BuildJob $job): ?BuildStopCause
    {
        $key = $job->jobId()->value;
        $cause = $this->causes[$key] ?? null;
        unset($this->causes[$key]);

        return $cause;
    }

    public function reset(): void
    {
        $this->causes = [];
    }
}
