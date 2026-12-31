<?php

declare(strict_types=1);

namespace Intakt\Core\Git\Contract;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

// Made per head and path, so the container has no reason to hold it.
#[Exclude]
final readonly class FloorHit
{
    public function __construct(
        public ApprovalFloor $floor,
        public string $path,
    ) {
    }
}
