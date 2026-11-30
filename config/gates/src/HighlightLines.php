<?php

declare(strict_types=1);

namespace Intakt\Gates;

// A merge adds all its fragments to a first-parent line in one commit, so their order comes from the line of the parent it merged.
final readonly class HighlightLines
{
    private const int MERGE_PARENTS = 2;

    public function __construct(
        private HighlightGraph $graph,
        private HighlightLog $log,
    ) {
    }

    /**
     * @param list<string> $paths
     *
     * @return list<HighlightGroup>
     */
    public function groupsUpTo(string $commit, array $paths): array
    {
        return $this->groupsOn($this->log->lastAdditionsOn($this->graph->lineOf($commit), $paths));
    }

    /**
     * @param array<string, list<string>> $additions
     *
     * @return list<HighlightGroup>
     */
    private function groupsOn(array $additions): array
    {
        $groups = [];

        foreach ($additions as $commit => $paths) {
            $parents = $this->graph->parentsOf($commit);

            // Only a merge of two parents is taken apart, because a plain commit or an octopus merge has no one merged line to order by.
            $groups = [...$groups, ...self::MERGE_PARENTS === count($parents) ? $this->groupsOfMerge($parents[0], $parents[1], $paths) : [new HighlightGroup($paths)]];
        }

        return $groups;
    }

    /**
     * @param list<string> $paths
     *
     * @return list<HighlightGroup>
     */
    private function groupsOfMerge(string $first, string $merged, array $paths): array
    {
        $mergedLine = $this->graph->lineOf($merged);
        $held = $this->log->heldAtTheEndOf($mergedLine, $paths);
        $broughtIn = $this->log->lastAdditionsOn($this->graph->rangeOf($first, $merged), $held);
        $last = array_values(array_diff($paths, ...array_values($broughtIn)));

        // Restored fragments are told apart, because one that either parent's line had added before is older than the merge that adds it again.
        $restored = array_merge(...array_values($this->log->lastAdditionsOn([...$this->graph->lineOf($first), ...$mergedLine], $last)));

        return [...$this->groupsOn($broughtIn), ...[] === $last ? [] : [new HighlightGroup($last, $restored)]];
    }
}
