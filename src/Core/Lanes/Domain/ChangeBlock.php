<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Domain;

// A run of removed and added lines with no unchanged line between them, so a word diff compares what replaced what.
final readonly class ChangeBlock
{
    // Keyed by the line's place in the block, because the place tells which lines left as moved; with the unchanged lines before the block, because a heading among them may enclose moved text.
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
