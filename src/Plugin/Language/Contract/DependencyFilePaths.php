<?php

declare(strict_types=1);

namespace Intakt\Plugin\Language\Contract;

// The manifest and lock files the dependency policy reads, from the repository's root, so the caller reads them at each revision it compares.
final readonly class DependencyFilePaths
{
    /**
     * @var non-empty-list<string>
     */
    public array $paths;

    // Variadic after a first path, so a language can never name no file at all.
    public function __construct(string $first, string ...$more)
    {
        $this->paths = [$first, ...array_values($more)];
    }
}
