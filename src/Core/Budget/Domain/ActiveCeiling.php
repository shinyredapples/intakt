<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Domain;

use DateTimeImmutable;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// Carries the end with the percent, because the ranking must know when the configured ceiling decides again.
#[Exclude]
final readonly class ActiveCeiling
{
    public function __construct(
        public float $ceiling,
        public DateTimeImmutable $until,
    ) {
    }
}
