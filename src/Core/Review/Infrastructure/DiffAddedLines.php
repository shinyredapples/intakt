<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

// Gives each line a diff adds as its file and its number in the changed file, because a dropped quote's nearest lines are shown at their place and their text is read from the checked-out file; and each line it removes at its place in the old file, because a change that only deletes has no other line to cite. The two lists are never merged, because each side numbers its own file. A line starting with "diff --git " or "@@" is always a header, since every hunk line starts with a space, "+", "-" or "\".
final readonly class DiffAddedLines
{
    private const string HUNK = '~^@@ -(\d+)(?:,\d+)? \+(\d+)(?:,\d+)? @@~';

    private const string ADDED = '+';

    private const string REMOVED = '-';

    public function __construct(private DiffPaths $paths)
    {
    }

    /**
     * @return list<array{string, int}>
     */
    public function in(string $diff): array
    {
        return $this->linesIn($diff, self::ADDED);
    }

    /**
     * @return list<array{string, int}>
     */
    public function removedIn(string $diff): array
    {
        return $this->linesIn($diff, self::REMOVED);
    }

    /**
     * @return list<array{string, int}>
     */
    private function linesIn(string $diff, string $sign): array
    {
        $files = preg_split('~^(?=diff --git )~m', $diff);
        $lines = [];

        foreach (false === $files ? [] : $files as $file) {
            $lines = [...$lines, ...$this->linesInFile($file, $sign)];
        }

        return $lines;
    }

    /**
     * @return list<array{string, int}>
     */
    private function linesInFile(string $file, string $sign): array
    {
        $paths = $this->paths->in($file);
        $hunks = preg_split('~^(?=@@)~m', $file);
        if ([] === $paths || false === $hunks) {
            return [];
        }

        // The last path is the changed file's own and the first the old one, because a rename or a copy names its source first.
        $path = self::ADDED === $sign ? array_last($paths) : $paths[0];
        $lines = [];
        // The first part is the file header, because its "+++" and "---" lines are no changed lines.
        foreach (array_slice($hunks, 1) as $hunk) {
            $lines = [...$lines, ...$this->linesInHunk($path, $hunk, $sign)];
        }

        return $lines;
    }

    /**
     * @return list<array{string, int}>
     */
    private function linesInHunk(string $path, string $hunk, string $sign): array
    {
        // Without the line break that ends the hunk, because the empty text after it is no line of the file.
        $lines = explode("\n", str_ends_with($hunk, "\n") ? substr($hunk, 0, -1) : $hunk);
        if (1 !== preg_match(self::HUNK, array_shift($lines), $header)) {
            return [];
        }

        $number = (int) $header[self::ADDED === $sign ? 2 : 1];
        $changed = [];

        foreach ($lines as $line) {
            if (str_starts_with($line, $sign)) {
                $changed[] = [$path, $number];
            }

            $number += $this->holdsALineOfThisSide($line, $sign) ? 1 : 0;
        }

        return $changed;
    }

    // A line of the other side and a "\ No newline" note hold no line of this side's file; an empty line counts, because it is a blank context line whose space a tool trimmed, with or without its carriage return.
    private function holdsALineOfThisSide(string $line, string $sign): bool
    {
        return str_starts_with($line, $sign) || str_starts_with($line, ' ') || '' === $line || "\r" === $line;
    }
}
