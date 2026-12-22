<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Domain;

// A table opens only at a row above a delimiter row of as many cells, because a "|" anywhere else is text (https://github.github.com/gfm/#tables-extension-).
final readonly class TableRow
{
    private const string DELIMITERS = '/^\|?[ \t]*:?-+:?[ \t]*(?:\|[ \t]*:?-+:?[ \t]*)*\|?[ \t]*$/';

    public static function isHeader(string $line, string $next): bool
    {
        $delimiters = trim($next, " \t\r\n>");

        return str_contains($delimiters, '|') && 1 === preg_match(self::DELIMITERS, $delimiters) && self::cellsIn($line) === self::cellsIn($delimiters);
    }

    private static function cellsIn(string $row): int
    {
        $cells = preg_split('/(?<!\\\\)\|/', trim($row));
        $cells = false === $cells ? throw TextNotRead::because(preg_last_error_msg()) : $cells;
        $edges = 1 < count($cells) ? array_filter([array_first($cells), array_last($cells)], static fn (string $edge): bool => '' === $edge) : [];

        return count($cells) - count($edges);
    }
}
