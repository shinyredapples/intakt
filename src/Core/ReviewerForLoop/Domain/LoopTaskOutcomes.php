<?php

declare(strict_types=1);

namespace Intakt\Core\ReviewerForLoop\Domain;

final readonly class LoopTaskOutcomes
{
    public function __construct(
        public int $task,
        public RecordedCount $builds,
        public RecordedCount $sendBacks,
        // Null when the task was not merged in the week, because its cycles count in the week of its merge only.
        public ?RecordedCount $cycles = null,
    ) {
    }
}
