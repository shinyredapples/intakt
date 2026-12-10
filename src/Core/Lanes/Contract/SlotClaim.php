<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Contract;

use DateTimeImmutable;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// One claim of a build slot: the slot keeps its moment, so a build queued for it can tell its own claim from a later claim of the same task in the same slot.
#[Exclude]
final readonly class SlotClaim
{
    public function __construct(
        public string $project,
        public int $task,
        public int $slot,
        public DateTimeImmutable $claimedAt,
    ) {
    }
}
