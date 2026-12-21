<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Domain;

use Closure;

// One to one, because each match consumes one removed and one added occurrence (docs/design/05-architecture/07-reviews.md): a removed line that reappears among the added lines leaves the measure with its partner.
final class MovedLines
{
    /**
     * @param list<PatchedFile> $files
     *
     * @return list<PatchedFile>
     */
    public static function leftOut(array $files): array
    {
        $unmatched = self::withoutPairs($files, static fn (string $line): string => $line, inPlace: true);

        // Only between pages, because a move rewrites a link to point at the text's new page, and a target edited where the line stands moved nothing.
        return self::withoutPairs($unmatched, static fn (string $line): string => preg_replace('/\]\([^)]*\)/', '](#)', $line) ?? $line, inPlace: false);
    }

    /**
     * @param list<PatchedFile>       $files
     * @param Closure(string): string $keyOf
     *
     * @return list<PatchedFile>
     */
    private static function withoutPairs(array $files, Closure $keyOf, bool $inPlace): array
    {
        $removed = $added = [];
        foreach ($files as $at => $file) {
            [$removed[$at], $added[$at]] = self::countsIn($file, $keyOf);
            if (!$inPlace) {
                [$removed[$at], $added[$at]] = [self::beyond($removed[$at], $added[$at]), self::beyond($added[$at], $removed[$at])];
            }
        }

        // One budget per side for the whole change, spent across every file and block, so no copy finds a partner another copy already used.
        $removedBudget = $addedBudget = self::shared(self::totalOf($removed), self::totalOf($added));
        foreach ($files as $at => $file) {
            $blocks = [];
            foreach ($file->blocks as $block) {
                $blocks[] = new ChangeBlock(
                    self::remaining($block->removed, $keyOf, $removed[$at], $removedBudget),
                    self::remaining($block->added, $keyOf, $added[$at], $addedBudget),
                );
            }
            $files[$at] = $file->withBlocks($blocks);
        }

        return $files;
    }

    /**
     * @param Closure(string): string $keyOf
     *
     * @return array{array<string, int>, array<string, int>}
     */
    private static function countsIn(PatchedFile $file, Closure $keyOf): array
    {
        $removed = $added = [];
        foreach ($file->canHoldMovedText() ? $file->blocks : [] as $block) {
            $removed = [...$removed, ...$block->removed];
            $added = [...$added, ...$block->added];
        }

        return [self::counted($removed, $keyOf), self::counted($added, $keyOf)];
    }

    // Under a prefixed key, because PHP turns a numeric string key into an integer.
    /**
     * @param list<string>            $lines
     * @param Closure(string): string $keyOf
     *
     * @return array<string, int>
     */
    private static function counted(array $lines, Closure $keyOf): array
    {
        $counts = [];
        foreach ($lines as $line) {
            if ('' !== trim($line)) {
                $key = '='.$keyOf($line);
                $counts[$key] = ($counts[$key] ?? 0) + 1;
            }
        }

        return $counts;
    }

    /**
     * @param array<string, int> $counts
     * @param array<string, int> $others
     *
     * @return array<string, int>
     */
    private static function beyond(array $counts, array $others): array
    {
        foreach ($counts as $key => $count) {
            $counts[$key] = max(0, $count - ($others[$key] ?? 0));
        }

        return $counts;
    }

    /**
     * @param array<int, array<string, int>> $countsByFile
     *
     * @return array<string, int>
     */
    private static function totalOf(array $countsByFile): array
    {
        $total = [];
        foreach ($countsByFile as $counts) {
            foreach ($counts as $key => $count) {
                $total[$key] = ($total[$key] ?? 0) + $count;
            }
        }

        return $total;
    }

    /**
     * @param array<string, int> $removed
     * @param array<string, int> $added
     *
     * @return array<string, int>
     */
    private static function shared(array $removed, array $added): array
    {
        $shared = [];
        foreach (array_intersect_key($removed, $added) as $key => $count) {
            $shared[$key] = min($count, $added[$key]);
        }

        return $shared;
    }

    /**
     * @param list<string>            $lines
     * @param Closure(string): string $keyOf
     * @param array<string, int>      $inFile
     * @param array<string, int>      $budget
     *
     * @return list<string>
     */
    private static function remaining(array $lines, Closure $keyOf, array &$inFile, array &$budget): array
    {
        $kept = [];
        foreach ($lines as $line) {
            $key = '='.$keyOf($line);
            if (($inFile[$key] ?? 0) > 0 && ($budget[$key] ?? 0) > 0) {
                --$inFile[$key];
                --$budget[$key];

                continue;
            }

            $kept[] = $line;
        }

        return $kept;
    }
}
