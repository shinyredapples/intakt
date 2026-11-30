<?php

declare(strict_types=1);

namespace Intakt\Plugin\WorkSource\Contract;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

// The address as the review rounds store it, so a reader can ask the status of its latest round.
#[Exclude]
final readonly class TaskChange
{
    public function __construct(
        public string $address,
    ) {
    }
}
