<?php

declare(strict_types=1);

namespace Intakt\Gates;

// The fragments that share one place, because nothing in the history orders them among each other.
final readonly class HighlightGroup
{
    /**
     * @param list<string> $paths
     * @param list<string> $restored
     */
    public function __construct(
        public array $paths,
        public array $restored = [],
    ) {
    }
}
