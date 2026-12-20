<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

use DateTimeImmutable;
use Intakt\Core\Review\Contract\Labels;

final readonly class LandingTask
{
    public function __construct(
        public bool $open,
        public DateTimeImmutable $updatedAt,
        public Labels $labels,
    ) {
    }
}
