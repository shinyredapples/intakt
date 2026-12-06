<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Domain;

use DateTimeImmutable;
use Intakt\Core\Build\Contract\OutcomeCause;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class HandOverItem
{
    public function __construct(
        public string $project,
        public int $task,
        public OutcomeCause $cause,
        public DateTimeImmutable $since,
    ) {
    }
}
