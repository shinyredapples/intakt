<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Infrastructure;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

// Text fields only, so a row that does not fit the contract still deserializes and LedgerAccountPicks decides what it reads as.
#[Exclude]
final readonly class AccountHandedOff
{
    public function __construct(
        public string $leftProvider,
        public string $left,
        public string $cause,
        public string $tookProvider,
        public string $took,
        public string $at,
    ) {
    }
}
