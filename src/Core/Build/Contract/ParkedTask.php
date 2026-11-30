<?php

declare(strict_types=1);

namespace Intakt\Core\Build\Contract;

final readonly class ParkedTask
{
    public function __construct(
        public int $number,
    ) {
    }
}
