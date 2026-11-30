<?php

declare(strict_types=1);

namespace Intakt\Gates;

// The fragments that share one place, because nothing in the history orders them among each other; fragments a merge restored name the older commit whose place they wait for.
final readonly class HighlightGroup
{
    /**
     * @param list<string> $paths
     * @param list<string> $writtenAgain
     */
    public function __construct(
        public array $paths,
        public ?string $placeOf = null,
        public array $writtenAgain = [],
    ) {
    }
}
