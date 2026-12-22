<?php

declare(strict_types=1);

namespace Intakt\Core\Build\Contract;

use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;

// Names the blocker's merge commit, because the merge of main that follows must bring it into the held head.
final readonly class BlockerMerge
{
    public function __construct(
        public string $project,
        public ChangeId $change,
        public CommitId $head,
        public ChangeId $blocker,
        public CommitId $mergeCommit,
        // The gate the blocker fixed, because the hand-over excuses the head's failure of that gate alone.
        public string $gate,
    ) {
    }
}
