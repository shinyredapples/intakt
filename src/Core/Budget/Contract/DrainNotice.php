<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Contract;

use DateTimeImmutable;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// Derived on each read from the drains in effect, so it needs no record of its own and leaves the moment the drain ends or is lifted; the notice moment orders it among the outages.
#[Exclude]
final readonly class DrainNotice
{
    public function __construct(
        public DateTimeImmutable $placedAt,
        // Null for a drain with no end of its own, such as a deploy's, because the last moment a database can store tells the owner nothing.
        public ?DateTimeImmutable $until,
        public DateTimeImmutable $noticedAt,
    ) {
    }
}
