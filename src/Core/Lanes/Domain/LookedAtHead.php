<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Domain;

use DateTimeImmutable;

// A queued head with what this turn's read of its CI found, so the admission never reads the forge itself.
final readonly class LookedAtHead
{
    public function __construct(
        public ReviewLaneHead $head,
        public HeadLook $look,
    ) {
    }

    public function isPendingSince(DateTimeImmutable $at): bool
    {
        return HeadLook::Pending === $this->look && $this->head->pendingSince instanceof DateTimeImmutable && $this->head->pendingSince <= $at;
    }

    // Compared by the entry's id, which every replacement renews, so a newer head of the same change is another entry.
    /**
     * @param list<ReviewLaneHead> $heads
     */
    public function isAmong(array $heads): bool
    {
        return array_any($heads, fn (ReviewLaneHead $one): bool => $one->id->equals($this->head->id));
    }
}
