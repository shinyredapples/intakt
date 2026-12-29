<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Domain;

use Intakt\Core\Review\Contract\RedCiCause;
use Intakt\Plugin\Forge\Contract\FailedJobsResult;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// What the forge and the clone told about a red run, gathered before the publication lock and the transaction because both may wait on the network.
#[Exclude]
final readonly class JudgedRedRun
{
    public function __construct(
        public RedCiCause $cause,
        public FailedJobsResult $failedJobs,
        public bool $containedMain,
    ) {
    }
}
