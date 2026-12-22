<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Domain;

// A run of removed and added lines with no unchanged line between them, so a word diff compares what replaced what.
final readonly class ChangeBlock
{
    // Keyed by the line's place in the block, which stays when a moved line leaves; the unchanged lines before the block lead back to what encloses it.
    /**
     * @param array<int, string> $removed
     * @param array<int, string> $added
     * @param list<string>       $before
     */
    public function __construct(
        public array $removed,
        public array $added,
        public array $before = [],
    ) {
    }
}
