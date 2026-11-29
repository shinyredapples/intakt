<?php

declare(strict_types=1);

namespace Intakt\Core\Build\Contract;

// Untrusted text the builder wrote, as every text of a ParkedQuestion is.
final readonly class ParkedChoice
{
    public function __construct(
        public string $text,
    ) {
    }
}
