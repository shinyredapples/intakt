<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\CountCheckRuns;

final readonly class CheckRuns
{
    public function __construct(
        public int $count,
        public int $seconds,
    ) {
    }
}
