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
    ) {
    }
}
