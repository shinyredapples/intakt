<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Domain;

enum MovedLineMatch: string
{
    case Identical = 'identical';
    // Only between pages, because a move rewrites a link to point at the text's new page, and a target edited where the line stands moved nothing.
    case RewrittenLink = 'rewritten_link';

    // A code span outside a link's text is skipped, and brackets right after a word are an index or a call and no link, because a code sample that changed moved nothing. Only the target goes, so an edited title still counts.
    private const string LINK_TARGET = '/(?<!`)(`++).*?(?<!`)\1(?!`)(*SKIP)(*FAIL)|(?<![\w\])\\\\])(\[(?:[^\[\]`]++|`[^`]*+`)*+\])\([^()\s]*+(?=\)|\s+["\'])/';

    // In bytes, because each backtick run without a partner scans the rest of its line: two lines of a megabyte on each page took over a minute.
    private const int LONGEST_LINE_WITH_LINKS = 10_000;

    // Under a prefix, because PHP turns a numeric string key into an integer.
    public function keyOf(string $line): string
    {
        return '='.(self::Identical === $this || strlen($line) > self::LONGEST_LINE_WITH_LINKS ? $line : preg_replace(self::LINK_TARGET, '$2(#', $line) ?? $line);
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
