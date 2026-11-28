<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Infrastructure;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

// Text fields only, so a row that does not fit the contract still deserializes and LedgerAccountPicks decides what it reads as.
#[Exclude]
final readonly class AccountPicked
{
    /**
     * @param list<PickedLeftOut> $leftOut
     */
    public function __construct(
        public string $provider,
        public ?string $picked,
        public array $leftOut,
        public string $at,
    ) {
    }
}
