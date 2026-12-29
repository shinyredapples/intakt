<?php

declare(strict_types=1);

namespace Intakt\Core\Git\Domain;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

// Main as one commit id and not as a branch, because a mirror update can move the branch between two reads, which would then judge the head against two mains.
#[Exclude]
final readonly class ComparedHead
{
    public function __construct(
        public string $repository,
        public string $main,
        public string $head,
    ) {
    }
}
