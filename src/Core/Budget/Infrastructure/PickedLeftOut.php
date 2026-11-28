<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Infrastructure;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

// The account by its name alone, because the row's provider names the rest of its key.
#[Exclude]
final readonly class PickedLeftOut
{
    public function __construct(
        public string $account,
        public string $cause,
        public ?string $resetsAt,
    ) {
    }
}
