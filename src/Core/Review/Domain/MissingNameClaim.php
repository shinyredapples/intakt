<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Domain;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

// A finding's claim that a name is missing, with the kind word its text gives the name ("class", "method"; empty when it gives none), because the kind decides which declaration disproves the claim; a value built per finding, not a service.
#[Exclude]
final readonly class MissingNameClaim
{
    public function __construct(
        public string $name,
        public string $kind,
    ) {
    }
}
