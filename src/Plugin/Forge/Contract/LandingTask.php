<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

use DateTimeImmutable;
use Intakt\Core\Review\Contract\Labels;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class LandingTask
{
    public function __construct(
        public bool $open,
        public DateTimeImmutable $updatedAt,
        public Labels $labels,
    ) {
    }
}
