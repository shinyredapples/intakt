<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\Contract;

// The round whose verdict carried the ask, because the owner approves the verdict they were shown, and whether that approval is recorded.
final readonly class ProtectedAsk
{
    public function __construct(
        public string $round,
        public ProtectedAskState $state,
    ) {
    }
}
