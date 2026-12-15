<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Infrastructure;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

// The mark's content: the token of the deploy's drain, or null once the owner changed the drain, and whether the deploy found the install idle.
#[Exclude]
final readonly class DeployMark
{
    public function __construct(
        public ?string $drain,
        public bool $closed,
    ) {
    }
}
