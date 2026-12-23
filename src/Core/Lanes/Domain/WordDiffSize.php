<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Domain;

// The characters of the words a block removes and adds, so a long line with one changed word counts that word and not the line.
final readonly class WordDiffSize
{
    // A block whose middle is larger is matched along its shortest edit script instead, because the table would cost more than the answer is worth.
    private const int MATCHING_CELLS = 4_000_000;

    /**
     * @param array<int, string> $removed
     * @param array<int, string> $added
     */
    public static function of(array $removed, array $added, MatchingWork $work): int
    {
        $old = self::wordsOf($removed);
        $new = self::wordsOf($added);
        [$old, $new] = self::withoutCommonEnds($old, $new);

        return self::lengthOf($old) + self::lengthOf($new) - 2 * self::matchedLength($old, $new, $work);
    }

    /**
     * @param array<int, string> $lines
     *
     * @return list<string>
     */
    private static function wordsOf(array $lines): array
    {
        $words = preg_split('/\s+/', implode(' ', $lines), -1, PREG_SPLIT_NO_EMPTY);

        return false === $words ? [] : $words;
    }

    /**
     * @param list<string> $old
     * @param list<string> $new
     *
     * @return array{list<string>, list<string>}
     */
    private static function withoutCommonEnds(array $old, array $new): array
    {
        $start = 0;
        $most = min(count($old), count($new));
        while ($start < $most && $old[$start] === $new[$start]) {
            ++$start;
        }

        $end = 0;
        while ($end < $most - $start && $old[count($old) - 1 - $end] === $new[count($new) - 1 - $end]) {
            ++$end;
        }

        return [array_slice($old, $start, count($old) - $start - $end), array_slice($new, $start, count($new) - $start - $end)];
    }

    /**
     * @param list<string> $words
     */
    private static function lengthOf(array $words): int
    {
        return array_sum(array_map(mb_strlen(...), $words));
    }

    /**
     * @param list<string> $old
     * @param list<string> $new
     */
    private static function matchedLength(array $old, array $new, MatchingWork $work): int
    {
        $cells = count($old) * count($new);
        if ($cells > self::MATCHING_CELLS || !$work->allows($cells)) {
            return ShortestEdit::matchedLength($old, $new, $work);
        }

        $work->spend($cells);

        return self::longestMatch($old, $new);
    }

    /**
     * @param list<string> $old
     * @param list<string> $new
     */
    private static function longestMatch(array $old, array $new): int
    {
        $previous = array_fill(0, count($new) + 1, 0);
        foreach ($old as $word) {
            $row = [0];
            foreach ($new as $at => $other) {
                $row[$at + 1] = $word === $other ? $previous[$at] + mb_strlen($word) : max($previous[$at + 1], $row[$at]);
            }
            $previous = $row;
        }

        return $previous[count($new)];
    }
}
