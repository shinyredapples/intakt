<?php

declare(strict_types=1);

namespace Intakt\Plugin\Language\Contract;

final readonly class NewPackage
{
    public function __construct(
        public string $name,
    ) {
    }
}
