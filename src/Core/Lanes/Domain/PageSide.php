<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Domain;

use Closure;

// The old or the new page of a file as far as the patch shows it. A line that encloses moved text counts whole, also when it moved or did not change, so it leaves its block, because no word of it may count twice.
final readonly class PageSide
{
    /**
     * @param list<string>                   $enclosing
     * @param array<int, array<int, string>> $left
     */
    private function __construct(
        public array $enclosing,
        public array $left,
    ) {
    }

    /**
     * @param Closure(ChangeBlock): array<int, string> $side
     * @param list<ChangeBlock>                        $whole
     * @param list<ChangeBlock>                        $unmoved
     */
    public static function of(Closure $side, array $whole, array $unmoved, MatchingWork $scan): self
    {
        $left = array_map($side, $unmoved);
        $lines = self::linesOfPage($side, $whole);
        $moved = array_filter($lines, static fn (array $line): bool => null !== $line[1] && !isset($left[$line[1][0]][$line[1][1]]));

        $enclosing = [];
        foreach ([] === $moved ? [] : EnclosingLines::of(array_column($lines, 0), array_fill_keys(array_keys($moved), true), $scan) as $at) {
            [$text, $place] = $lines[$at];
            $enclosing[] = $text;
            if (null !== $place) {
                unset($left[$place[0]][$place[1]]);
            }
        }

        return new self($enclosing, $left);
    }

    /**
     * @param Closure(ChangeBlock): array<int, string> $side
     * @param list<ChangeBlock>                        $whole
     * @param list<ChangeBlock>                        $unmoved
     *
     * @return array<int, array<int, string>>
     */
    public static function withLinks(Closure $side, array $whole, array $unmoved, MatchingWork $scan): array
    {
        $left = array_map($side, $unmoved);
        $lines = self::linesOfPage($side, $whole);
        foreach (EnclosingLines::linesWithoutLinks(array_column($lines, 0), $scan) as $at) {
            $place = $lines[$at][1];
            if (null !== $place) {
                unset($left[$place[0]][$place[1]]);
            }
        }

        return $left;
    }

    /**
     * @param Closure(ChangeBlock): array<int, string> $side
     * @param list<ChangeBlock>                        $whole
     *
     * @return list<array{string, array{int, int}|null}>
     */
    private static function linesOfPage(Closure $side, array $whole): array
    {
        return array_merge(...array_map(static fn (int $at, ChangeBlock $block): array => self::linesOf($at, $block->before, $side($block)), array_keys($whole), $whole));
    }

    /**
     * @param list<string>       $before
     * @param array<int, string> $changed
     *
     * @return list<array{string, array{int, int}|null}>
     */
    private static function linesOf(int $block, array $before, array $changed): array
    {
        return [
            ...array_map(static fn (string $text): array => [$text, null], $before),
            ...array_map(static fn (int $line, string $text): array => [$text, [$block, $line]], array_keys($changed), $changed),
        ];
    }
}
