<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Domain;

// Tells whether a code span goes on past the end of a line, because what looks like a link in one is code.
final readonly class MarkdownCodeSpan
{
    /**
     * @param int $open the backticks that opened a span above the line, 0 for none
     *
     * @return int the backticks of the span still open after the line, 0 for none
     */
    public static function openAfter(string $line, int $open): int
    {
        preg_match_all('/(\\\\*+)(`++)/', $line, $runs, PREG_SET_ORDER);
        foreach ($runs as [, $backslashes, $backticks]) {
            // A backslash escapes the first backtick outside a span only, because in one it is plain text.
            $length = strlen($backticks) - (0 === $open ? strlen($backslashes) % 2 : 0);
            $open = match ($open) {
                0 => $length,
                $length => 0,
                default => $open,
            };
        }

        return $open;
    }
}
