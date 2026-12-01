<?php

declare(strict_types=1);

namespace Intakt\Core\HandBack\Contract;

use Intakt\Core\Job\Contract\JobEventNotRecorded;
use Intakt\Core\Platform\Contract\ReportableFailure;
use RuntimeException;

// The job's seconds with the failure, because the check job ran in full before its end could not be written, so it still counts as a full check run.
final class CheckJobNotRecorded extends RuntimeException implements ReportableFailure
{
    private function __construct(public readonly int $jobSeconds, JobEventNotRecorded $failure)
    {
        parent::__construct($failure->getMessage(), 0, $failure);
    }

    public static function after(int $jobSeconds, JobEventNotRecorded $failure): self
    {
        return new self($jobSeconds, $failure);
    }
}
