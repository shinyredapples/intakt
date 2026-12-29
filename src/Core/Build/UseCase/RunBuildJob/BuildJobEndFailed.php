<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\RunBuildJob;

use Intakt\Core\Build\Domain\BuildStopCause;
use Intakt\Core\Build\Domain\SessionModel;
use Intakt\Core\Job\Contract\DockerEngineFailed;
use Intakt\Core\Job\Contract\JobEventNotRecorded;
use Intakt\Core\Platform\Contract\ReportableFailure;
use RuntimeException;

// Carries the stop cause and model of a job that failed after the runner was called, because the cause is read once, the Job contract's failures know nothing of a build's stop, and the job was given to that model all the same.
final class BuildJobEndFailed extends RuntimeException implements ReportableFailure
{
    private function __construct(
        DockerEngineFailed|JobEventNotRecorded $previous,
        public readonly ?BuildStopCause $stopCause,
        public readonly SessionModel $model,
    ) {
        // The original's message unchanged, because the failed build_job row records the same text as before the stop cause was kept.
        parent::__construct($previous->getMessage(), previous: $previous);
    }

    public static function after(DockerEngineFailed|JobEventNotRecorded $failure, ?BuildStopCause $stopCause, SessionModel $model): self
    {
        return new self($failure, $stopCause, $model);
    }
}
