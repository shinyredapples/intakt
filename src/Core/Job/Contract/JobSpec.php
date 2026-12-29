<?php

declare(strict_types=1);

namespace Intakt\Core\Job\Contract;

// Holds no environment and no mount but its inputs, so no forge credential or signing key can reach a job; the login its egress may hold goes to the job's proxy only.
final readonly class JobSpec
{
    public const string WORK_AREA = '/work';
    public const string OUTPUT_DIRECTORY = '/output';
    public const string KEPT_FOLDER = '/kept';

    /**
     * @param list<JobInput> $inputs
     */
    public function __construct(
        public JobId $id,
        public string $image,
        public JobCommand $command,
        public array $inputs,
        public JobLimits $limits,
        public JobEgress $egress,
        public ?JobKeptFolder $kept = null,
        // Never handed to the job, which gets its login as an input or, for a build, only the use of it through its proxy; the runner needs the value to keep it out of the ledger.
        public ?HeldLogin $heldLogin = null,
        // Named by the caller, because only it knows which output file its result can do without; the runner leaves that file out rather than refuse an output that fits only without it.
        public ?string $optionalOutput = null,
    ) {
    }
}
