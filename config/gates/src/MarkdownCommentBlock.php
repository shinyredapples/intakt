<?php

declare(strict_types=1);

namespace Intakt\Gates;

// Because CommonMark runs an HTML block opened by "<!--" at the start of a line or list item to the line holding "-->", no blank line, quote marker or fence marker inside ends it, and every pass reads that state here.
enum MarkdownCommentBlock: string
{
    case Outside = 'outside';
    case Open = 'open';

    private const string OPENING = '/^ {0,3}(?:(?:[-+*]|\d{1,9}[.)])[ \t]+)?<!--/';
    private const string CLOSING = '-->';

    public static function startsAt(string $line): bool
    {
        return 1 === preg_match(self::OPENING, $line);
    }

    public function after(string $line): self
    {
        if (self::Open === $this) {
            return str_contains($line, self::CLOSING) ? self::Outside : self::Open;
        }

        $opens = 1 === preg_match(self::OPENING, $line, $opening) && !str_contains(substr($line, strlen($opening[0])), self::CLOSING);

        return $opens ? self::Open : self::Outside;
    }
}
