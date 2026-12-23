<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Contract;

use Intakt\Core\Platform\Contract\QueryMessage;
use Intakt\Core\Review\Contract\ChangeSource;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;

// Asks for the whole change of exactly this commit from the watched project's clone, because the size contract measures what the review would read, and the clone is where the review reads it.
final readonly class WholeChangeAt implements QueryMessage
{
    public function __construct(
        public ChangeSource $source,
        public ChangeId $change,
        public CommitId $head,
    ) {
    }
}
