<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Domain;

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
        $removed = self::countsOf($files, static fn (ChangeBlock $block): array => $block->removed);
        $added = self::countsOf($files, static fn (ChangeBlock $block): array => $block->added);
        $removedBudget = $addedBudget = array_intersect_key($removed, $added);
        foreach ($removedBudget as $key => $count) {
            $removedBudget[$key] = $addedBudget[$key] = min($count, $added[$key]);
        }

        return array_map(static fn (PatchedFile $file): PatchedFile => $file->canHoldMovedText() ? $file->withBlocks(array_map(
            static fn (ChangeBlock $block): ChangeBlock => new ChangeBlock(self::remaining($block->removed, $removedBudget), self::remaining($block->added, $addedBudget)),
            $file->blocks,
        )) : $file, $files);
    }

    // A link rewritten to point at the text's new page still matches, because its target is the one thing a move changes.
    private static function keyOf(string $line): string
    {
        return preg_replace('/\]\([^)]*\)/', '](#)', $line) ?? $line;
    }

    /**
     * @param list<PatchedFile>                   $files
     * @param callable(ChangeBlock): list<string> $lines
     *
     * @return array<string, int>
     */
    private static function countsOf(array $files, callable $lines): array
    {
        $counts = [];
        foreach ($files as $file) {
            if (!$file->canHoldMovedText()) {
                continue;
            }

            foreach ($file->blocks as $block) {
                foreach ($lines($block) as $line) {
                    if ('' !== trim($line)) {
                        $key = self::keyOf($line);
                        $counts[$key] = ($counts[$key] ?? 0) + 1;
                    }
                }
            }
        }

        return $counts;
    }

    /**
     * @param list<string>       $lines
     * @param array<string, int> $budget
     *
     * @return list<string>
     */
    private static function remaining(array $lines, array &$budget): array
    {
        $kept = [];
        foreach ($lines as $line) {
            $key = self::keyOf($line);
            if ('' !== trim($line) && ($budget[$key] ?? 0) > 0) {
                --$budget[$key];

                continue;
            }

            $kept[] = $line;
        }

        return $kept;
    }
}
