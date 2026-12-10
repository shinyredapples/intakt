<?php

declare(strict_types=1);

namespace Intakt\Core\Job\Contract;

final readonly class JobResult
{
    /**
     * @param list<StartCheck> $failedStartChecks
     */
    public function __construct(
        public JobEnd $end,
        public JobOutput $output,
        // The start checks the runner read as failed from the marked log, empty in full mode, because the job's own output cannot prove the check passed (#4700).
        public array $failedStartChecks = [],
    ) {
    }
}
