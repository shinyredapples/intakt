<?php

declare(strict_types=1);

namespace Intakt\Core\ReviewerForLoop\Domain;

final readonly class MergedTask
{
    public function __construct(
        public int $task,
        public int $cycles,
        public TaskTokens $tokens,
    ) {
    }
}
