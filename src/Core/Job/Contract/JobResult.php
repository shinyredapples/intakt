<?php

declare(strict_types=1);

namespace Intakt\Core\Job\Contract;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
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
        // Null unless the vendor's last answer to the job's CLI was a limit, because a CLI can wait out a short one and go on.
        public ?VendorLimit $vendorLimit = null,
        // True only when the vendor's own last answer rejected the login, as the job's proxy saw it, because the job can forge whatever its CLI prints.
        public bool $loginRejected = false,
    ) {
    }

    // A tunnel only, because the proxy lets nothing else through; the host is compared without case, as the proxy matches it.
    public function refusedATunnelTo(string $target): bool
    {
        return array_any($this->egressRefusals, static fn (EgressRefusal $refusal): bool => 'CONNECT' === $refusal->method && 0 === strcasecmp($target, $refusal->target));
    }
}
