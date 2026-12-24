<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

use Intakt\Core\Platform\Contract\CommandMessage;

// Sent in the transaction that hands a head over past the review size limit, so the forge gets the answer only once the hand-over committed and a caller waiting on the head can act. Without the numbers, because the handler publishes the ones the ledger recorded.
final readonly class PublishSizeHandOver implements CommandMessage
{
    public function __construct(
        public string $project,
        public string $change,
        public string $head,
    ) {
    }
}
