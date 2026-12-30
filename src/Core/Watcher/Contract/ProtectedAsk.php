<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\Contract;

// The round whose verdict carried the ask, because an approval recorded by an earlier release names it (none for a head covered by questions about its decisions alone), and what the owner decided about the head since.
final readonly class ProtectedAsk
{
    public function __construct(
        public ?string $round,
        public ProtectedAskState $state,
    ) {
    }

    // Only a request at the end is about a reviewed head, because a question about a decision is asked before any review and covers later heads too.
    public function isRequest(): bool
    {
        return null !== $this->round;
    }
}
