<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RunReviewRound;

// A reviewer's failed or blocked end with its reason, already safe for the ledger, so a store that met a lock records the same end on redelivery instead of reviewing again; never the exception, because a provider's message can echo a key.
final readonly class PendingReviewerEnd
{
    private function __construct(
        public ReviewerEnd $end,
        public string $reason,
        private ?string $cause = null,
    ) {
    }

    // With a key-safe cause where there is one, because a failure that is only a class name does not say what went wrong.
    public static function failed(string $failure, ?string $cause = null): self
    {
        return new self(ReviewerEnd::Failed, $failure, $cause);
    }

    public static function blocked(string $reason): self
    {
        return new self(ReviewerEnd::Blocked, $reason);
    }

    // Not set at all on a stamp that a worker of the earlier release queued, because unserialize() skips the constructor.
    public function cause(): ?string
    {
        return $this->cause ?? null;
    }

    public function isBlocked(): bool
    {
        return ReviewerEnd::Blocked === $this->end;
    }
}
