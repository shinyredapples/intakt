<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Contract;

use Intakt\Core\Platform\Contract\QueryMessage;
use Intakt\Core\Review\Contract\ChangeSource;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;

// Asks whether the head holds the base's newest commit instead of which commit that is, because the base can move between two reads and a caller that compares their answers would take a head behind it for a current one (#5861).
final readonly class HoldsBaseAt implements QueryMessage
{
    public function __construct(
        public ChangeSource $source,
        public ChangeId $change,
        public CommitId $head,
        // The base's commit as the forge named it, because a clone an outside job fetches can be older than the forge.
        public CommitId $named,
    ) {
    }
}
