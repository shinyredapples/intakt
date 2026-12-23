<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Contract;

use Intakt\Core\Platform\Contract\QueryMessage;
use Intakt\Core\Review\Contract\ChangeSource;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;

// Asks only for the commit WholeChangeAt would diff this head from, because a recorded size holds as long as that commit is the same and needs no second diff then.
final readonly class MergeBaseAt implements QueryMessage
{
    public function __construct(
        public ChangeSource $source,
        public ChangeId $change,
        public CommitId $head,
    ) {
    }
}
