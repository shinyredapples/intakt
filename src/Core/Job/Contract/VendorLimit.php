<?php

declare(strict_types=1);

namespace Intakt\Core\Job\Contract;

use DateTimeImmutable;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// The vendor's own refusal of the account a job signs in with, as the job's login gateway saw it, because what the job writes about a limit could be made up.
#[Exclude]
final readonly class VendorLimit
{
    public function __construct(
        // Null when the vendor named no end the gateway could read, because a guessed one would hold the account too long or too short.
        public ?DateTimeImmutable $resetsAt,
    ) {
    }
}
