<?php

declare(strict_types=1);

namespace Intakt\Core\ReviewerForLoop\Infrastructure;

use Intakt\Core\Ledger\Contract\RecordedEvent;

final readonly class TaskEvent
{
    public function __construct(
        public int $task,
        public RecordedEvent $recorded,
    ) {
    }
}
