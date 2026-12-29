<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

use Intakt\Core\Platform\Contract\QueryMessage;
use Intakt\Plugin\Forge\Contract\CommitId;

// By the head and not by a round, because the watcher also asks before its next round of the head exists; whoever started the rounds, because each of them can write to the pull request under its own token.
final readonly class RoundsOnHead implements QueryMessage
{
    public function __construct(
        public string $project,
        public string $change,
        public CommitId $head,
    ) {
    }
}
