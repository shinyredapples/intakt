<?php

declare(strict_types=1);

namespace Intakt\Tests\Support;

final readonly class DiffRead
{
    // A wildcard projection on review_round reads every stored diff without naming the column, so it counts as a diff read too (#5268); a wildcard inside parentheses, as in COUNT(*), selects no column.
    public static function isMadeBy(string $sql): bool
    {
        if (1 === preg_match('/\bdiff\b/i', $sql)) {
            return true;
        }

        return 1 === preg_match('/\breview_round\b/i', $sql)
            && 1 === preg_match('/(?<![\w(.])(?:(?:\w+|"[^"]+"|`[^`]+`)\.)?\*(?=\s*(?:,|\bFROM\b))/i', $sql);
    }
}
