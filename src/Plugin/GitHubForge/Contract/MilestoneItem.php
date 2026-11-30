<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Contract;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

// An issue or a pull request, because GitHub lists both in a milestone under one numbering.
#[Exclude]
final readonly class MilestoneItem
{
    public function __construct(
        public int $number,
    ) {
    }
}
