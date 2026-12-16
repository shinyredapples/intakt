<?php

declare(strict_types=1);

namespace Intakt\Gates;

final readonly class MarkdownQuotes
{
    private const string MARKER = '/^ {0,3}>[ \t]?/';

    /**
     * @return array{int, string}
     */
    public function unquoted(string $line, int $deepest = PHP_INT_MAX): array
    {
        $depth = 0;

        while ($depth < $deepest && 1 === preg_match(self::MARKER, $line, $marker)) {
            $line = substr($line, strlen($marker[0]));
            ++$depth;
        }

        return [$depth, $line];
    }
}
