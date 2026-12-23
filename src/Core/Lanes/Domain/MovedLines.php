<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Domain;

// One to one, because each match consumes one removed and one added occurrence (docs/design/05-architecture/07-reviews.md): a removed line that reappears among the added lines leaves the measure with its partner, and what encloses it on either page stays. A line carried from main never matches, because its pair is an edit.
final class MovedLines
{
    /**
     * @param list<PatchedFile> $files
     *
     * @return list<PatchedFile>
     */
    public static function leftOut(array $files, CarriedLines $carried, MatchingWork $scan): array
    {
        $unmatched = self::withoutPairs($files, MovedLineMatch::Identical, $carried);
        $linking = array_map(static fn (PatchedFile $whole, PatchedFile $left): PatchedFile => self::withLinks($whole, $left, $scan), $files, $unmatched);
        $left = array_map(self::withoutMoved(...), $unmatched, $linking, self::withoutPairs($linking, MovedLineMatch::RewrittenLink, $carried));

        $measured = array_map(static fn (PatchedFile $whole, PatchedFile $unmoved): PatchedFile => self::withWhatEncloses($whole, $unmoved, $scan), $files, $left);

        // The change as it is, because a scan that stopped early misses lines that enclose moved text, and a line that does not count as moved only counts more.
        return $scan->isOverdrawn() ? $files : $measured;
    }

    /**
     * @param list<PatchedFile> $files
     *
     * @return list<PatchedFile>
     */
    private static function withoutPairs(array $files, MovedLineMatch $match, CarriedLines $carried): array
    {
        $counts = array_map(static fn (PatchedFile $file): array => self::countsIn($file, $match, $carried), $files);
        [$removed, $added] = [array_column($counts, 0), array_column($counts, 1)];
        $shared = self::shared(self::totalOf($removed), self::totalOf($added));
        [$removedBudget, $addedBudget] = [new MovedLineBudget($match, $removed, $shared), new MovedLineBudget($match, $added, $shared)];

        $left = [];
        foreach ($files as $at => $file) {
            $left[] = $file->withBlocks(array_map(
                static fn (ChangeBlock $block): ChangeBlock => new ChangeBlock($removedBudget->leftOf($at, $block->removed), $addedBudget->leftOf($at, $block->added), $block->before),
                $file->blocks,
            ));
        }

        return $left;
    }

    /**
     * @return array{array<string, int>, array<string, int>}
     */
    private static function countsIn(PatchedFile $file, MovedLineMatch $match, CarriedLines $carried): array
    {
        if (!$file->canHoldMovedText()) {
            return [[], []];
        }

        $removed = $match->countsOf($carried->leftOutOf(array_merge(...array_map(static fn (ChangeBlock $block): array => $block->removed, $file->blocks))));
        $added = $match->countsOf($carried->leftOutOf(array_merge(...array_map(static fn (ChangeBlock $block): array => $block->added, $file->blocks))));

        return MovedLineMatch::Identical === $match ? [$removed, $added] : [self::beyond($removed, $added), self::beyond($added, $removed)];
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

    // Only the lines Markdown reads links on, because an edited code sample is no link that a move rewrote.
    private static function withLinks(PatchedFile $whole, PatchedFile $left, MatchingWork $scan): PatchedFile
    {
        if (!$whole->canHoldMovedText()) {
            return $left;
        }

        [$old, $new] = [static fn (ChangeBlock $block): array => $block->removed, static fn (ChangeBlock $block): array => $block->added];
        $removed = PageSide::of($old, $whole->blocks)->withLinks(array_map($old, $left->blocks), $scan);
        $added = PageSide::of($new, $whole->blocks)->withLinks(array_map($new, $left->blocks), $scan);

        return $left->withBlocks(array_map(static fn (array $old, array $new): ChangeBlock => new ChangeBlock($old, $new), $removed, $added));
    }

    private static function withoutMoved(PatchedFile $left, PatchedFile $linking, PatchedFile $unpaired): PatchedFile
    {
        return $left->withBlocks(array_map(
            static fn (ChangeBlock $block, ChangeBlock $links, ChangeBlock $kept): ChangeBlock => new ChangeBlock(
                array_diff_key($block->removed, array_diff_key($links->removed, $kept->removed)),
                array_diff_key($block->added, array_diff_key($links->added, $kept->added)),
            ),
            $left->blocks,
            $linking->blocks,
            $unpaired->blocks,
        ));
    }

    private static function withWhatEncloses(PatchedFile $whole, PatchedFile $left, MatchingWork $scan): PatchedFile
    {
        if (!$whole->canHoldMovedText()) {
            return $left;
        }

        [$old, $new] = [static fn (ChangeBlock $block): array => $block->removed, static fn (ChangeBlock $block): array => $block->added];
        [$aboveRemoved, $removed] = PageSide::of($old, $whole->blocks)->withWhatEncloses(array_map($old, $left->blocks), $scan);
        [$aboveAdded, $added] = PageSide::of($new, $whole->blocks)->withWhatEncloses(array_map($new, $left->blocks), $scan);

        return new PatchedFile($whole->path, array_map(static fn (array $gone, array $come): ChangeBlock => new ChangeBlock($gone, $come), $removed, $added), [...$aboveRemoved, ...$aboveAdded]);
    }
}
