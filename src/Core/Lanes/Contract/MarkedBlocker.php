<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Contract;

use DateTimeImmutable;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class MarkedBlocker
{
    public function __construct(
        public string $project,
        public int $issue,
        public string $change,
        public string $head,
        public DateTimeImmutable $greenAt,
    ) {
    }
}
