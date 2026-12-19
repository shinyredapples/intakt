<?php

declare(strict_types=1);

namespace Intakt\Core\Job\Contract;

final readonly class JobResult
{
    /**
     * @param list<StartCheck>    $failedStartChecks
     * @param list<EgressRefusal> $egressRefusals
     */
    public function __construct(
        public JobEnd $end,
        public JobOutput $output,
        // The start checks the runner read as failed from the marked log, empty in full mode, because the job's own output cannot prove the check passed (#4700).
        public array $failedStartChecks = [],
        // The requests the job's egress proxy refused, as the ledger records them, because a refused request can be the cause of the job's failure that only its caller can tell (#5272).
        public array $egressRefusals = [],
    ) {
    }
}
