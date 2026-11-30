<?php

declare(strict_types=1);

namespace Intakt\Core\Memory\Contract;

// Kept apart from ProjectMemory because reviewers must be able to read memory without being able to write it.
interface MemoryIndex
{
    public function index(MemoryEntry $entry): void;

    // Settling the same finding on the same code again replaces its entry, so a redelivery adds nothing; a settlement on other code is kept beside it, so an older delivery never takes the place of a newer one.
    public function settle(SettledFinding $finding): void;

    public function forget(SettledFinding $finding): void;
}
