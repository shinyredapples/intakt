<?php

declare(strict_types=1);

namespace Intakt\Core\Merge\Contract;

use Intakt\Core\Platform\Contract\CommandMessage;

// Queued in the transaction that ends the turn, because the watcher kept this merge of main out of review only while that turn could still land it.
final readonly class MergeLeftUnlanded implements CommandMessage
{
    public function __construct(
        public string $project,
        public string $change,
        public string $merged,
    ) {
    }
}
