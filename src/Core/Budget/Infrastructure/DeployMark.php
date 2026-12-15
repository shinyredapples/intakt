<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Infrastructure;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

// The drain is null once the owner changed it, because only the deploy's own drain, named by its token, may hold rounds back after the deploy ends.
#[Exclude]
final readonly class DeployMark
{
    public function __construct(
        public ?string $drain,
        public bool $closed,
    ) {
    }
}
