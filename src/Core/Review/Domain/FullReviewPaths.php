<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Domain;

// A delta that touches one of these is shown whole, because a generated, vendored or lock file changes with what produced it, which the delta alone does not show: docs/design/05-architecture/07-reviews.md
final readonly class FullReviewPaths
{
    private const array FOLDERS = ['vendor', 'node_modules', 'generated'];

    private const array FILES = ['package-lock.json', 'npm-shrinkwrap.json', 'pnpm-lock.yaml'];

    private const array SUFFIXES = ['.lock', '.min.js', '.min.css'];

    private const string GENERATED_NAME = '.generated.';

    /**
     * @param list<string> $paths
     */
    public function anyIn(array $paths): bool
    {
        return array_any($paths, $this->asksForTheWholeDiff(...));
    }

    private function asksForTheWholeDiff(string $path): bool
    {
        $segments = explode('/', $path);
        $name = (string) array_pop($segments);

        return [] !== array_intersect($segments, self::FOLDERS)
            || in_array($name, self::FILES, true)
            || array_any(self::SUFFIXES, static fn (string $suffix): bool => str_ends_with($name, $suffix))
            || str_contains($name, self::GENERATED_NAME);
    }
}
