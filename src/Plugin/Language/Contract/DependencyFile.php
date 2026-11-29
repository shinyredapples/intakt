<?php

declare(strict_types=1);

namespace Intakt\Plugin\Language\Contract;

final readonly class DependencyFile
{
    public function __construct(
        public string $path,
        public string $contents,
    ) {
    }
}
