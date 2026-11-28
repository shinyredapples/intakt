<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Infrastructure;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

// Text fields only, like AccountPicked, so a row that does not fit the contract still deserializes.
#[Exclude]
final readonly class AccountHandedOff
{
    public function __construct(
        public string $provider,
        public string $left,
        public string $cause,
        public string $takenBy,
        public string $at,
    ) {
    }
}
