<?php

declare(strict_types=1);

namespace Intakt\Core\Merge\Domain;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

// A person can release a change by number. A caller acting on an earlier read must protect a newer head.
#[Exclude]
final readonly class ChangeHead
{
    public function __construct(
        public string $project,
        public string $change,
        public ?string $head = null,
    ) {
    }
}
