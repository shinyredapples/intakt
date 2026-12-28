<?php

declare(strict_types=1);

namespace Intakt\Core\Memory\Contract;

use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\Uid\UuidV7;

// Where a task stood when its job stopped at a vendor limit, apart from the memory other tasks read, because it says nothing about the project: docs/design/05-architecture/10-shared-project-memory.md#hand-off-at-a-limit
#[Exclude]
final readonly class HandOffNote
{
    public function __construct(
        public string $project,
        public int $task,
        public string $text,
        // The id in the message store and never the words, because the note holds only what Intakt itself knows.
        public UuidV7 $conversation,
        // How many runs of the task started before the one that wrote it, because a run's id says nothing about the order.
        public int $runNumber,
    ) {
    }
}
