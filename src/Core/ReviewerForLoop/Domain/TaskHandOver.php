<?php

declare(strict_types=1);

namespace Intakt\Core\ReviewerForLoop\Domain;

final readonly class TaskHandOver
{
    // As text, because the lane's causes of a missed CI start are no OutcomeCause.
    public function __construct(
        public int $task,
        public string $cause,
    ) {
    }
}
