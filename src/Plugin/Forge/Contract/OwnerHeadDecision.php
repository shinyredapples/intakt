<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

use DateTimeImmutable;

// What the owner decided about one head, with the forge's own time of it, because only that time orders two decisions a watcher read in different passes. The note is the owner's text as the forge returned it, so it is fenced like any outside text before a model reads it. The review is the forge's id of the one it was given in, or null for a comment, because two approvals can share one second.
final readonly class OwnerHeadDecision
{
    public function __construct(
        public OwnerDecisionKind $kind,
        public DateTimeImmutable $decidedAt,
        public string $note = '',
        public ?string $review = null,
    ) {
    }

    // In one second a send-back wins, because a forge keeps whole seconds and only an approval that is provably later overrides the owner's send-back.
    public function overrides(self $earlier): bool
    {
        return match ($this->decidedAt <=> $earlier->decidedAt) {
            1 => true,
            0 => OwnerDecisionKind::Changes === $this->kind && OwnerDecisionKind::Approval === $earlier->kind,
            -1 => false,
        };
    }

    // An approval of that very second too, because a dismissed approving review keeps its own time; never a send-back, because only the owner's later approval lifts one.
    public function isVoidedBy(?DateTimeImmutable $approvalsVoidedUntil): bool
    {
        return OwnerDecisionKind::Approval === $this->kind && $approvalsVoidedUntil instanceof DateTimeImmutable && $this->decidedAt <= $approvalsVoidedUntil;
    }
}
