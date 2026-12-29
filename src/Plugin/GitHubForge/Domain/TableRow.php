<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Domain;

// A table opens only at a row above a delimiter row of as many cells, because a "|" anywhere else is text (https://github.github.com/gfm/#tables-extension-).
final readonly class TableRow
{
    private const string DELIMITERS = '/^ {0,3}\|? *:?-+:? *(?:\| *:?-+:? *)*\|? *$/';

    public static function isHeader(string $line, string $next): bool
    {
        return false !== strpbrk($next, '|:') && 1 === preg_match(self::DELIMITERS, $next) && self::cellCount($line) === self::cellCount($next);
    }

    // Each cell with the "|" before it, because the cells joined again must give the row back; GitHub splits them before it reads code spans, so a backtick never pairs across a "|".
    /**
     * @return list<string>
     */
    public static function cellsOf(string $row): array
    {
        $cells = preg_split('/(?<!\\\\)(?=\|)/', $row, flags: PREG_SPLIT_NO_EMPTY);

        return false === $cells ? throw TextNotRead::because(preg_last_error_msg()) : $cells;
    }

    private static function cellCount(string $row): int
    {
        $cells = self::cellsOf(trim($row));

        return count($cells) - ('|' === array_last($cells) ? 1 : 0);
    }
}
