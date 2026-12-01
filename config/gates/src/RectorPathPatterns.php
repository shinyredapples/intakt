<?php

declare(strict_types=1);

namespace Intakt\Gates;

// Since 2.9.0 Rector also hands the paths of its configuration to each parallel worker inside one shell command string, which Linux caps at 128 KiB; Rector expands a path with a star itself, so one pattern stands for all files of a folder.
final readonly class RectorPathPatterns
{
    /**
     * @param list<string>                $paths
     * @param list<string>                $files
     * @param array<string, list<string>> $folded
     */
    private function __construct(public array $paths, private string $root, private array $files, private array $folded)
    {
    }

    /**
     * @param list<string> $files
     */
    public static function of(string $root, array $files): self
    {
        // Because Rector expands a pattern under its own working directory, which PHP names without symlinks, the folders are read under that name too.
        $physical = realpath($root);
        $root = false === $physical ? $root : $physical;
        $paths = [];
        $folded = [];

        foreach (self::byFolder($files) as $prefix => $selected) {
            $pattern = $prefix.'*.php';
            $matched = self::matchedBy($root, $pattern);

            // Because a pattern that matches a file outside the selection would check files nobody selected, it replaces paths only when it matches selected regular files and nothing else.
            if (count($matched) < 2 || [] !== array_diff($matched, $selected) || [] !== self::notFiles($root, $matched)) {
                $paths = [...$paths, ...$selected];

                continue;
            }

            $paths = [...$paths, $pattern, ...array_values(array_diff($selected, $matched))];
            $folded[$pattern] = $matched;
        }

        return new self($paths, $root, $files, $folded);
    }

    // Because Rector expands the patterns after they were made, a file that came or went in between changes what it checked, and Rector itself does not notice.
    /**
     * @return list<string>
     */
    public function changed(): array
    {
        clearstatcache();
        $patterns = array_filter($this->folded, fn (array $matched, string $pattern): bool => self::matchedBy($this->root, $pattern) !== $matched, ARRAY_FILTER_USE_BOTH);

        return [...self::notFiles($this->root, $this->files), ...array_keys($patterns)];
    }

    /**
     * @param list<string> $files
     *
     * @return array<string, list<string>>
     */
    private static function byFolder(array $files): array
    {
        $folders = [];

        foreach ($files as $file) {
            $folders[str_contains($file, '/') ? dirname($file).'/' : ''][] = $file;
        }

        return $folders;
    }

    /**
     * @return list<string>
     */
    private static function matchedBy(string $root, string $pattern): array
    {
        $found = glob($root.'/'.$pattern);

        return array_map(static fn (string $path): string => substr($path, strlen($root) + 1), false === $found ? [] : $found);
    }

    /**
     * @param list<string> $paths
     *
     * @return list<string>
     */
    private static function notFiles(string $root, array $paths): array
    {
        return array_values(array_filter($paths, static fn (string $path): bool => !is_file($root.'/'.$path)));
    }
}
