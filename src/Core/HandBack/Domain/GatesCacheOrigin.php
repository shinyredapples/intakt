<?php

declare(strict_types=1);

namespace Intakt\Core\HandBack\Domain;

// Whose cache it is and which commit of main left it, so a later check can tell how far behind an entry is.
final readonly class GatesCacheOrigin
{
    public function __construct(
        public string $repository,
        public string $commit,
        public GatesCacheKey $key,
    ) {
    }
}
