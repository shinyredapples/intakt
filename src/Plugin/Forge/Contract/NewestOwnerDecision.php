<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

use DateTimeImmutable;

// The newest decision that still counts, beside the moment up to which the forge voids every approval of the head, because a caller that recorded an approval must tell one the forge voided since from an owner who decided nothing.
final readonly class NewestOwnerDecision
{
    // The approvals shown are the times of all the forge still holds for the head, also one that does not count, because only an approval missing here was deleted; null when the forge was not asked for them. The unplaced ones stand on a head the forge can no longer name, so each may be one recorded for this head or one of another head.
    /**
     * @param ?list<DateTimeImmutable> $approvalsShown
     * @param list<OwnerHeadDecision>  $unplacedApprovals
     */
    public function __construct(
        public ?OwnerHeadDecision $decision,
        public ?DateTimeImmutable $approvalsVoidedUntil = null,
        public ?array $approvalsShown = null,
        public array $unplacedApprovals = [],
    ) {
    }

    // With an approval recorded before this read void up to its time once the forge no longer shows it, because the forge keeps no trace of a comment the owner deleted.
    public function comparedWith(?OwnerHeadDecision $recorded): self
    {
        if (OwnerDecisionKind::Approval !== $recorded?->kind || null === $this->approvalsShown || $this->stillShows($recorded)) {
            return $this;
        }

        return new self($this->decision, max($recorded->decidedAt, $this->approvalsVoidedUntil ?? $recorded->decidedAt), $this->approvalsShown, $this->unplacedApprovals);
    }

    // An unplaced one only by its review, because an approval of another head can share the recorded one's second; so one recorded without its review counts as gone.
    private function stillShows(OwnerHeadDecision $recorded): bool
    {
        return array_any($this->approvalsShown ?? [], static fn (DateTimeImmutable $shown): bool => 0 === ($shown <=> $recorded->decidedAt))
            || (null !== $recorded->review && array_any($this->unplacedApprovals, static fn (OwnerHeadDecision $unplaced): bool => $unplaced->review === $recorded->review));
    }
}
