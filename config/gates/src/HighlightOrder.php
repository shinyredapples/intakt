<?php

declare(strict_types=1);

namespace Intakt\Gates;

// A place is the position of the first-parent commit that added a fragment (inside a merge, of the commit on its merged parent's line), because only that says which change reached the branch later.
final readonly class HighlightOrder
{
    private const int UNCOMMITTED = PHP_INT_MAX;

    private const int UNKNOWN_START = PHP_INT_MIN;

    /**
     * @param array<string, int> $places
     * @param list<string>       $restored
     */
    public function __construct(
        private array $places = [],
        private array $restored = [],
    ) {
    }

    /**
     * @param list<HighlightGroup> $groups
     */
    public static function ofGroups(array $groups): self
    {
        $places = [];
        $restored = [];

        foreach ($groups as $place => $group) {
            $places = [...$places, ...array_fill_keys(array_map(basename(...), $group->paths), $place)];
            $restored = [...$restored, ...array_map(basename(...), $group->restored)];
        }

        return new self($places, $restored);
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

    // A restored fragment may belong anywhere before the merge that restored it, so it has no order to any fragment up to that merge.
    private function startOf(string $name): int
    {
        return in_array($name, $this->restored, true) ? self::UNKNOWN_START : $this->placeOf($name);
    }

    private function placeOf(string $name): int
    {
        return $this->places[$name] ?? self::UNCOMMITTED;
    }
}
