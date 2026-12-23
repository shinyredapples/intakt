<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Domain;

// Reads the unified diff a forge returns for the whole change, one file at a time; a binary file has no hunk and so no lines.
final readonly class PatchReader
{
    /**
     * @return list<PatchedFile>
     */
    public static function read(string $patch): array
    {
        $files = [];
        $chunks = preg_split('/^(?=diff --git )/m', $patch, -1, PREG_SPLIT_NO_EMPTY);
        foreach (false === $chunks ? [] : $chunks as $chunk) {
            $file = self::fileOf($chunk);
            if ($file instanceof PatchedFile) {
                $files[] = $file;
            }
        }

        return $files;
    }

    private static function fileOf(string $chunk): ?PatchedFile
    {
        $lines = explode("\n", $chunk);
        $first = array_shift($lines);
        $start = array_find_key($lines, static fn (string $line): bool => str_starts_with($line, '@@'));
        if (null === $start || !str_starts_with($first, 'diff --git ')) {
            return null;
        }

        $blocks = self::blocksOf(array_slice($lines, $start));

        return [] === $blocks ? null : new PatchedFile(self::pathIn(array_slice($lines, 0, $start), self::pathOf($first)), $blocks);
    }

    /**
     * @param list<string> $lines
     *
     * @return list<ChangeBlock>
     */
    private static function blocksOf(array $lines): array
    {
        $blocks = [];
        $before = [];
        $changed = [];
        // With one unchanged line at the end, because the last block has nothing after it that closes it.
        foreach ([...$lines, ' '] as $line) {
            if (in_array($line[0] ?? ' ', ['+', '-', '\\'], true)) {
                $changed[] = $line;

                continue;
            }

            if ([] !== $changed) {
                $blocks[] = new ChangeBlock(self::signed('-', $changed), self::signed('+', $changed), self::signed(' ', $before));
                [$before, $changed] = [[], []];
            }

            $before[] = $line;
        }

        return $blocks;
    }

    /**
     * @param list<string> $lines
     *
     * @return list<string>
     */
    private static function signed(string $sign, array $lines): array
    {
        return array_map(static fn (string $line): string => substr($line, 1), array_values(array_filter($lines, static fn (string $line): bool => ($line[0] ?? ' ') === $sign)));
    }

    private static function pathOf(string $line): string
    {
        $names = substr($line, strlen('diff --git '));
        $at = strrpos($names, ' b/');

        return false === $at ? '' : substr($names, $at + 3);
    }

    /**
     * @param list<string> $header
     */
    private static function pathIn(array $header, string $fallback): string
    {
        $path = $fallback;
        $oldPath = null;
        foreach ($header as $line) {
            $name = self::named($line);
            match (true) {
                str_starts_with($line, '--- ') && str_starts_with($name, 'a/') => $oldPath = substr($name, 2),
                str_starts_with($line, '+++ ') && str_starts_with($name, 'b/') => $path = substr($name, 2),
                '+++ /dev/null' === $line => $path = $oldPath ?? $path,
                default => null,
            };
        }

        return $path;
    }

    // Git ends a name that holds a space with a tab and writes one with unusual characters in C quotes; a tab inside a name is always quoted, so the last one is never part of it.
    private static function named(string $line): string
    {
        $name = substr($line, 4);
        $name = str_ends_with($name, "\t") ? substr($name, 0, -1) : $name;

        return str_starts_with($name, '"') ? stripcslashes(substr($name, 1, -1)) : $name;
    }
}
