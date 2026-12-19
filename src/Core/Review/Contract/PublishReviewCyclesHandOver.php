<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

use Intakt\Core\Platform\Contract\CommandMessage;

// Sent in the transaction that hands a head over at the review cycle limit, so the forge gets the answer only once the hand-over committed and a caller waiting on the head can act; the limit travels with it, because the published text names the limit the lane applied.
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
