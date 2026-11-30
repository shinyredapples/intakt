<?php

declare(strict_types=1);

namespace Intakt\Gates;

// A place is the position of the first-parent commit that added a fragment (inside a merge, of the commit on its merged parent's line; for one a merge restored, of the commit that added it before), because only that says which change reached the branch later.
final readonly class HighlightOrder
{
    private const int UNCOMMITTED = PHP_INT_MAX;

    private const int UNKNOWN_START = PHP_INT_MIN;

    /**
     * @param array<string, int> $places
     * @param list<string>       $writtenAgain
     */
    public function __construct(
        private array $places = [],
        private array $writtenAgain = [],
    ) {
    }

    /**
     * @param list<HighlightGroup> $groups
     */
    public static function ofGroups(array $groups): self
    {
        $places = [];
        $writtenAgain = [];

        foreach ($groups as $place => $group) {
            $places = [...$places, ...array_fill_keys(array_map(basename(...), $group->paths), $place)];
            $writtenAgain = [...$writtenAgain, ...array_map(basename(...), $group->writtenAgain)];
        }

        return new self($places, $writtenAgain);
    }

    public function compare(string $a, string $b): int
    {
        // Between fragments with no known order the names only fix where rows go on the page, because two of them that set the same row stop the assembly.
        $byPlace = $this->startOf($a) <=> $this->startOf($b);

        return 0 === $byPlace ? strnatcmp($a, $b) : $byPlace;
    }

    public function knowsToComeBefore(string $earlier, string $later): bool
    {
        return $this->placeOf($earlier) < $this->startOf($later);
    }

    // A fragment a merge wrote again, after its parents' lines had added and deleted it, may belong anywhere before that merge, so it has no order to any fragment up to that merge.
    private function startOf(string $name): int
    {
        return in_array($name, $this->writtenAgain, true) ? self::UNKNOWN_START : $this->placeOf($name);
    }

    private function placeOf(string $name): int
    {
        return $this->places[$name] ?? self::UNCOMMITTED;
    }
}
