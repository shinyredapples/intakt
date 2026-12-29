<?php

declare(strict_types=1);

namespace Intakt\Core\Maintainer\Domain;

final readonly class Advisory
{
    public function __construct(
        public string $id,
        public string $package,
    ) {
    }
}
