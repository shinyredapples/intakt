<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

use Intakt\Core\Platform\Contract\CommandMessage;

// Sent in the transaction that hands a head over at the review cycle limit, so the forge gets the answer only once the hand-over committed and a caller waiting on the head can act. The handler publishes the limit of the newest hand-over the ledger holds for the head, not this one (issue #5292); the limit stays in the message, because a message queued before that change is stored with it.
final readonly class PublishReviewCyclesHandOver implements CommandMessage
{
    public function __construct(
        public string $project,
        public string $change,
        public string $head,
        public int $limit,
    ) {
    }
}
