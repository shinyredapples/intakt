<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Domain;

// A run of removed and added lines with no unchanged line between them, so a word diff compares what replaced what.
final readonly class ChangeBlock
{
    /**
     * @param list<string> $removed
     * @param list<string> $added
     */
    public function __construct(
        public array $removed,
        public array $added,
    ) {
    }
}
