<?php

declare(strict_types=1);

namespace Intakt\Core\Merge\Domain;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

// The head may stay unnamed, because a release that comes from the change alone (a push, a person) means whichever head of the change waits or lands, while one that read the holder must leave a newer head of the change alone.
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
