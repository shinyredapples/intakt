<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ReviewToken;

// The round with the head, because an approval settles only the findings the owner was shown: a later round of the same head (a stale mark, a full review again) asks the owner anew.
final readonly class AwaitedOwnerApproval
{
    public function __construct(
        public CommitId $head,
        public ReviewToken $round,
    ) {
    }
}
