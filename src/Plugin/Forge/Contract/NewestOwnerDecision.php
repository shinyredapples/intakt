<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

use DateTimeImmutable;

// The newest decision that still counts, beside the moment up to which the forge voids every approval of the head, because a caller that recorded an approval must tell one the forge voided since from an owner who decided nothing.
final readonly class NewestOwnerDecision
{
    public function __construct(
        public ?OwnerHeadDecision $decision,
        public ?DateTimeImmutable $approvalsVoidedUntil = null,
    ) {
    }
}
