<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Domain;

enum MovedLineMatch: string
{
    case Identical = 'identical';
    // Only between pages, because a move rewrites a link to point at the text's new page, and a target edited where the line stands moved nothing.
    case RewrittenLink = 'rewritten_link';

    // Under a prefix, because PHP turns a numeric string key into an integer.
    public function keyOf(string $line): string
    {
        return '='.(self::Identical === $this ? $line : preg_replace('/\]\([^)]*\)/', '](#)', $line) ?? $line);
    }

    /**
     * @param list<string> $lines
     *
     * @return array<string, int>
     */
    public function countsOf(array $lines): array
    {
        return array_count_values(array_map($this->keyOf(...), array_filter($lines, static fn (string $line): bool => '' !== trim($line))));
    }
}
