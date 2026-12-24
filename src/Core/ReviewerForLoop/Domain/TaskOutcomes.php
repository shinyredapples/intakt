<?php

declare(strict_types=1);

namespace Intakt\Core\ReviewerForLoop\Domain;

final readonly class TaskOutcomes
{
    /**
     * @param array<string, int> $handOversByCause
     */
    public function __construct(
        public int $task,
        public int $builds,
        public int $sendBacks,
        public array $handOversByCause,
        // Null when the task was not merged in the week, because its cycles and tokens count in the week of its merge only.
        public ?MergedTask $merged = null,
    ) {
    }
}
