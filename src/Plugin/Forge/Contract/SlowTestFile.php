<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

final readonly class SlowTestFile
{
    public function __construct(
        public string $file,
        public float $seconds,
    ) {
    }
}
