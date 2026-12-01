<?php

declare(strict_types=1);

namespace Intakt\Gates;

// Since 2.9.0 Rector also hands the paths of its configuration to each parallel worker inside one shell command string, which Linux caps at 128 KiB; Rector expands a path with a star itself, so one pattern stands for all files of a folder.
final readonly class RectorPathPatterns
{
    /**
     * @param list<string> $paths
     *
     * @return list<string>
     */
    public static function of(array $paths): array
    {
        $patterns = [];

        foreach (self::byFolder($paths) as $folder => $selected) {
            $pattern = $folder.'/*.php';
            $found = glob($pattern);
            $matched = false === $found ? [] : $found;

            // Because a pattern that matches a file outside the selection would check files nobody selected, it replaces paths only when it matches nothing else; a file created between this check and Rector's expansion of the pattern joins the run, which then checks one file more than selected, never one less.
            if (count($matched) < 2 || [] !== array_diff($matched, $selected)) {
                $patterns = [...$patterns, ...$selected];

                continue;
            }

            $patterns = [...$patterns, $pattern, ...array_values(array_diff($selected, $matched))];
        }

        return $patterns;
    }

    /**
     * @param list<string> $paths
     *
     * @return array<string, list<string>>
     */
    private static function byFolder(array $paths): array
    {
        $folders = [];

        foreach ($paths as $path) {
            $folders[dirname($path)][] = $path;
        }

        return $folders;
    }
}
