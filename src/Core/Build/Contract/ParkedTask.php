<?php

declare(strict_types=1);

namespace Intakt\Core\Build\Contract;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class ParkedTask
{
    public function __construct(
        public int $number,
    ) {
    }
}
