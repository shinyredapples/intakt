<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Contract;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class LabelRemoval
{
    public function __construct(
        public string $label,
        public string $removedBy,
    ) {
    }
}
