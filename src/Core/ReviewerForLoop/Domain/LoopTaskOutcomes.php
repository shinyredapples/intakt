<?php

declare(strict_types=1);

namespace Intakt\Core\ReviewerForLoop\Domain;

final readonly class LoopTaskOutcomes
{
    /**
     * @param array<string, int> $handOversByCause
     */
    public function __construct(
        public int $task,
        public RecordedCount $builds,
        public RecordedCount $sendBacks,
        // Only those Intakt recorded, so none of them does not mean that the loop handed nothing over.
        public array $handOversByCause,
        // Null when the task was not merged in the week, because its cycles and tokens count in the week of its merge only.
        public ?RecordedCount $cycles = null,
        public ?RecordedCount $tokens = null,
    ) {
    }
}
