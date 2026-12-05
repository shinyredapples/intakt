<?php

declare(strict_types=1);

namespace Intakt\Gates;

final readonly class MarkdownWords
{
    private const string WORD = '/[\p{L}\p{N}]/u';

    public function in(string $text): int
    {
        $tokens = preg_split('/\s+/u', trim($text), flags: PREG_SPLIT_NO_EMPTY);

        return false === $tokens ? 0 : count(array_filter($tokens, static fn (string $token): bool => 1 === preg_match(self::WORD, $token)));
    }
}
