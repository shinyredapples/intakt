<?php

declare(strict_types=1);

namespace Intakt\Plugin\Language\Contract;

// One file per path, and a file the revision does not hold is left out, so a missing file and an empty one stay apart.
final readonly class DependencyFiles
{
    /** @var list<DependencyFile> */
    private array $files;

    public function __construct(DependencyFile ...$files)
    {
        $byPath = [];
        foreach ($files as $file) {
            $byPath[$file->path] = $file;
        }

        $this->files = array_values($byPath);
    }

    /**
     * @return list<DependencyFile>
     */
    public function files(): array
    {
        return $this->files;
    }

    public function of(string $path): ?string
    {
        return array_find($this->files, static fn (DependencyFile $file): bool => $path === $file->path)?->contents;
    }
}
