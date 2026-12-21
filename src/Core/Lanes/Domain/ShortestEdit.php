<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Domain;

// Myers' greedy diff ("An O(ND) Difference Algorithm and Its Variations", 1986), which costs the number of changed words and not the size of the block, so a long block with few edits is matched exactly.
final readonly class ShortestEdit
{
    // Past this many edits in one search it goes on from the furthest point reached, so a block that changed whole still ends: the result is then a valid edit script that may count some kept words, never one that hides a change.
    private const int EDITS_AT_ONCE = 2000;

    /**
     * @param list<string> $old
     * @param list<string> $new
     */
    public static function matchedLength(array $old, array $new): int
    {
        $matched = 0;
        while ([] !== $old && [] !== $new) {
            [$oldRead, $newRead, $length] = self::furthest($old, $new);
            $matched += $length;
            $old = array_slice($old, $oldRead);
            $new = array_slice($new, $newRead);
        }

        return $matched;
    }

    // For each diagonal (old words read minus new words read) the furthest old word reached and the length matched on the way there.
    /**
     * @param non-empty-list<string> $old
     * @param non-empty-list<string> $new
     *
     * @return array{int, int, int}
     */
    private static function furthest(array $old, array $new): array
    {
        [$oldCount, $newCount] = [count($old), count($new)];
        $reached = [1 => 0];
        $lengths = [1 => 0];
        $best = [0, 0, 0];

        for ($edits = 0; $edits <= self::EDITS_AT_ONCE; ++$edits) {
            for ($diagonal = -$edits; $diagonal <= $edits; $diagonal += 2) {
                $adding = $reached[$diagonal + 1] ?? -1;
                $adding = $adding - $diagonal > $newCount ? -1 : $adding;
                $removing = ($reached[$diagonal - 1] ?? -2) + 1;
                $removing = $removing > $oldCount ? -1 : $removing;
                $at = max($adding, $removing);
                if ($at < 0) {
                    continue;
                }

                $length = $adding >= $removing ? $lengths[$diagonal + 1] : $lengths[$diagonal - 1];
                while ($at < $oldCount && $at - $diagonal < $newCount && $old[$at] === $new[$at - $diagonal]) {
                    $length += mb_strlen($old[$at]);
                    ++$at;
                }

                $reached[$diagonal] = $at;
                $lengths[$diagonal] = $length;
                if (2 * $at - $diagonal > $best[0] + $best[1]) {
                    $best = [$at, $at - $diagonal, $length];
                }

                if ($oldCount === $at && $newCount === $at - $diagonal) {
                    return $best;
                }
            }
        }

        return $best;
    }
}
