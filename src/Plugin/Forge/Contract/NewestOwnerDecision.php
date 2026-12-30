<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

use DateTimeImmutable;

// The newest decision that still counts, beside the moment up to which the forge voids every approval of the head, because a caller that recorded an approval must tell one the forge voided since from an owner who decided nothing.
final readonly class NewestOwnerDecision
{
    // The approvals shown are the times of all the forge still holds for the head, also one that does not count or that it can no longer place, because only an approval missing here was deleted. Null when the forge was not asked for them.
    /**
     * @param ?list<DateTimeImmutable> $approvalsShown
     */
    public function __construct(
        public ?OwnerHeadDecision $decision,
        public ?DateTimeImmutable $approvalsVoidedUntil = null,
        public ?array $approvalsShown = null,
    ) {
    }

    // With an approval recorded before this read void up to its time once the forge no longer shows it, because the forge keeps no trace of a comment the owner deleted.
    public function comparedWith(?OwnerHeadDecision $recorded): self
    {
        if (OwnerDecisionKind::Approval !== $recorded?->kind || null === $this->approvalsShown || array_any($this->approvalsShown, static fn (DateTimeImmutable $shown): bool => 0 === ($shown <=> $recorded->decidedAt))) {
            return $this;
        }

        return new self($this->decision, max($recorded->decidedAt, $this->approvalsVoidedUntil ?? $recorded->decidedAt), $this->approvalsShown);
    }
}
