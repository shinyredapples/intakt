<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

use Intakt\Core\Platform\Contract\CommandMessage;

// Without the reason, because the handler publishes the one the ledger recorded, and the head may have got a round since this was queued.
final readonly class PublishBootHandOver implements CommandMessage
{
    public function __construct(
        public string $project,
        public string $change,
        public string $head,
    ) {
    }
}
