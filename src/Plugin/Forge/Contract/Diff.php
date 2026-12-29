<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

final readonly class Diff
{
    private const string FILE_START = 'diff ';

    public function __construct(
        public string $patch,
        public ChangedFiles $files,
    ) {
    }

    /**
     * @return non-negative-int
     */
    public function addedLines(): int
    {
        return $this->countLinesStartingWith('+');
    }

    /**
     * @return non-negative-int
     */
    public function removedLines(): int
    {
        return $this->countLinesStartingWith('-');
    }

    /**
     * @return non-negative-int
     */
    private function countLinesStartingWith(string $marker): int
    {
        // Only lines inside a hunk are counted, because the "+++" and "---" file headers look like a changed line "++x" or "--x".
        $count = 0;
        $inHunk = false;
        $length = strlen($this->patch);

        // The start of each line and never the list of all lines, because a patch of millions of short lines would take more memory as a list than the watcher has.
        for ($start = 0; $start < $length; $start = $end + 1) {
            $line = substr($this->patch, $start, strlen(self::FILE_START));
            $inHunk = $this->hunkStateAt($line) ?? $inHunk;
            $count += $inHunk && str_starts_with($line, $marker) ? 1 : 0;
            $end = strpos($this->patch, "\n", $start);
            $end = false === $end ? $length : $end;
        }

        return $count;
    }

    private function hunkStateAt(string $line): ?bool
    {
        return match (true) {
            str_starts_with($line, self::FILE_START) => false,
            str_starts_with($line, '@@') => true,
            default => null,
        };
    }
}
