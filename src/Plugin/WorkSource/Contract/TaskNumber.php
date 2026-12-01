<?php

declare(strict_types=1);

namespace Intakt\Plugin\WorkSource\Contract;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class TaskNumber
{
    public function __construct(
        public int $value,
    ) {
    }
}
