<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Domain;

// Tells whether a code span goes on past the end of a line, because what looks like a link in one is code.
final readonly class MarkdownCodeSpan
{
    // In backticks, 0 for no open span, because only a run as long as the one that opened a span ends it.
    public static function openAfter(string $line, int $open): int
    {
        // From the first backslash of a run only, because a long run without a backtick would be tried again from each of its positions.
        preg_match_all('/(?<!\\\\)(\\\\*+)(`++)/', $line, $runs, PREG_SET_ORDER);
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
