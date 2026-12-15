<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Domain;

use DateTimeImmutable;

// A queued head with what its latest look found, because the row alone cannot tell red CI from pending: red keeps the pendingSince an earlier look wrote.
final readonly class LookedHead
{
    public function __construct(
        public ReviewLaneHead $head,
        public HeadLook $look,
        public ?DateTimeImmutable $firstGreenAt = null,
        // Also true when this very look confirmed the head, because the row the turn read predates that write.
        public bool $blocker = false,
    ) {
    }
}
