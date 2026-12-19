<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

// One attempt of a CI run, because a rerun keeps the run's number and only the attempt tells its check job apart.
final readonly class MainCiRun
{
    public function __construct(
        public int $id,
        public int $attempt,
    ) {
    }
}
