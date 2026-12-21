<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RunReviewRound;

// A reviewer's failed or blocked end with its reason, already safe for the ledger, so a store that met a lock records the same end on redelivery instead of reviewing again; never the exception, because a provider's message can echo a key.
final readonly class PendingReviewerEnd
{
    private function __construct(
        public ReviewerEnd $end,
        public string $reason,
    ) {
    }

    public static function failed(string $failure): self
    {
        return new self(ReviewerEnd::Failed, $failure);
    }

    public static function blocked(string $reason): self
    {
        return new self(ReviewerEnd::Blocked, $reason);
    }

    public function isBlocked(): bool
    {
        return ReviewerEnd::Blocked === $this->end;
    }
}
