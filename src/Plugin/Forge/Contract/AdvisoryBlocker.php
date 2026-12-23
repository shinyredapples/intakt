<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

// The text of the issue about the advisories that hit main, and a key of their set, so the forge tells two sets apart without knowing what an advisory is.
final readonly class AdvisoryBlocker
{
    public function __construct(
        public string $set,
        public string $title,
        public string $body,
    ) {
    }
}
