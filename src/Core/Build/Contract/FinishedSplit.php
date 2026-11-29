<?php

declare(strict_types=1);

namespace Intakt\Core\Build\Contract;

// One finished split as its record names it, because only the ledger says which issues are the umbrella's parts.
final readonly class FinishedSplit
{
    /** @var list<int> */
    public array $parts;

    // The key is the one each part's marker names, so a part is told from an issue of the same number another split filed after a remap.
    public function __construct(
        public int $umbrella,
        public string $key,
        int ...$parts,
    ) {
        $this->parts = array_values($parts);
    }
}
