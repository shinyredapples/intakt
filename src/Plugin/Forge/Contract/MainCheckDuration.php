<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

use DateTimeImmutable;

final readonly class MainCheckDuration
{
    public function __construct(
        public DateTimeImmutable $completedAt,
        public int $seconds,
    ) {
    }
}
