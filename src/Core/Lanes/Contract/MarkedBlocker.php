<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Contract;

use DateTimeImmutable;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// One head the lane confirmed and marked as a blocker, with the moment its look first saw that head green.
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
