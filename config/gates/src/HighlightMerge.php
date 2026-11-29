<?php

declare(strict_types=1);

namespace Intakt\Gates;

// One value, because ordering what a merge added needs the merge, its key on its line and both parents together.
final readonly class HighlightMerge
{
    public function __construct(
        public string $commit,
        public string $key,
        public string $first,
        public string $merged,
    ) {
    }

    public function keyOfItsOwn(int $width): string
    {
        // Above every position of the merged range, so the fragments the merge writes itself come after what it brought in.
        return $this->key.str_repeat('9', $width);
    }
}
