<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Infrastructure;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

// Its own provider, because a ranking spans providers and the row's provider is only the picked account's.
#[Exclude]
final readonly class PickedLeftOut
{
    public function __construct(
        public string $provider,
        public string $account,
        public string $cause,
        public ?string $resetsAt,
    ) {
    }
}
