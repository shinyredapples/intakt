<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Domain;

use Closure;

// The old or the new page of a file as far as the patch shows it. In flat lists, because a page can have millions of lines and an array for each would not fit the worker's memory.
final readonly class PageSide
{
    /**
     * @param list<string>          $lines
     * @param list<array{int, int}> $changed
     */
    private function __construct(
        private array $lines,
        // First page line and count for each block, because the lines themselves would be held twice.
        private array $changed,
    ) {
    }

    /**
     * @param Closure(ChangeBlock): array<int, string> $side
     * @param list<ChangeBlock>                        $whole
     */
    public static function of(Closure $side, array $whole): self
    {
        $parts = [];
        $changed = [];
        $at = 0;
        foreach ($whole as $block) {
            $lines = $side($block);
            $start = $at + count($block->before);
            $at = $start + count($lines);
            $changed[] = [$start, count($lines)];
            array_push($parts, $block->before, $lines);
        }

        return new self(array_merge(...$parts), $changed);
    }

    // What encloses moved text, and the lines left without it. A line that encloses moved text counts whole, also when it moved or did not change, so it leaves its block, because no word of it may count twice.
    /**
     * @param array<int, array<int, string>> $unmoved
     *
     * @return array{list<string>, array<int, array<int, string>>}
     */
    public function withWhatEncloses(array $unmoved, MatchingWork $scan): array
    {
        $moved = $this->movedLines($unmoved);
        $enclosing = [] === $moved ? [] : EnclosingLines::of($this->lines, $moved, $scan);

        return [array_map(fn (int $at): string => $this->lines[$at], $enclosing), $this->without($enclosing, $unmoved)];
    }

    /**
     * @param array<int, array<int, string>> $unmoved
     *
     * @return array<int, array<int, string>>
     */
    public function withLinks(array $unmoved, MatchingWork $scan): array
    {
        return $this->without(EnclosingLines::linesWithoutLinks($this->lines, $scan), $unmoved);
    }

    /**
     * @param array<int, array<int, string>> $unmoved
     *
     * @return array<int, true>
     */
    private function movedLines(array $unmoved): array
    {
        $moved = [];
        foreach ($this->changed as $block => [$start, $count]) {
            for ($line = 0; $line < $count; ++$line) {
                if (!isset($unmoved[$block][$line])) {
                    $moved[$start + $line] = true;
                }
            }
        }

        return $moved;
    }

    /**
     * @param list<int>                      $lines
     * @param array<int, array<int, string>> $unmoved
     *
     * @return array<int, array<int, string>>
     */
    private function without(array $lines, array $unmoved): array
    {
        $gone = array_fill_keys($lines, true);
        foreach ($this->changed as $block => [$start]) {
            foreach (array_keys($unmoved[$block]) as $line) {
                if (isset($gone[$start + $line])) {
                    unset($unmoved[$block][$line]);
                }
            }
        }

        return $unmoved;
    }
}
