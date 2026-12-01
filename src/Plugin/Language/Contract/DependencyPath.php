<?php

declare(strict_types=1);

namespace Intakt\Plugin\Language\Contract;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

// Relative to the repository's root, because git names a file of a revision so.
#[Exclude]
final readonly class DependencyPath
{
    public function __construct(
        public string $value,
    ) {
    }
}
