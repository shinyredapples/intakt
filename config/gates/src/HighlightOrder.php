<?php

declare(strict_types=1);

namespace Intakt\Gates;

// A place is the position of the first-parent commit that added a fragment (within a merge, of the commit on its merged parent's first-parent line), because only that line says which change reached the branch later; a fragment a merge holds from before its fork has no one position there, so it spans them all.
final readonly class HighlightOrder
{
    private const array UNCOMMITTED = [PHP_INT_MAX, PHP_INT_MAX];

    /**
     * @param array<string, array{int, int}> $places the first and the last place a fragment may stand at
     */
    public function __construct(
        private array $places = [],
    ) {
    }

    public function compare(string $a, string $b): int
    {
        // Within one place the names only fix where rows go on the page, because two fragments there that set the same row stop the assembly. Of two that start at one place, the one spanning more dates from before its merge's fork, so it goes first, as it did on the merged line.
        [$firstOfA, $lastOfA] = $this->placeOf($a);
        [$firstOfB, $lastOfB] = $this->placeOf($b);
        $byPlace = [$firstOfA, $lastOfB] <=> [$firstOfB, $lastOfA];

        return 0 === $byPlace ? strnatcmp($a, $b) : $byPlace;
    }

    public function knowsWhichCameFirst(string $a, string $b): bool
    {
        [$firstOfA, $lastOfA] = $this->placeOf($a);
        [$firstOfB, $lastOfB] = $this->placeOf($b);

        return $lastOfA < $firstOfB || $lastOfB < $firstOfA;
    }

    /**
     * @return array{int, int}
     */
    private function placeOf(string $name): array
    {
        return $this->places[$name] ?? self::UNCOMMITTED;
    }
}
