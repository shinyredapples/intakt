<?php

declare(strict_types=1);

namespace Intakt\Gates;

// A merge adds all its fragments to a first-parent line in one commit, so their order comes from the line of the parent it merged; a fragment it restores keeps the place it had before the branch deleted it.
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
     * @return list<HighlightGroup>|string
     */
    public function groupsUpTo(string $commit, array $paths): array|string
    {
        $line = $this->graph->lineOf($commit);

        return $this->groupsAlong($line, $this->log->lastAdditionsOn($line, $paths));
    }

    /**
     * @param list<string>                $line
     * @param array<string, list<string>> $additions
     *
     * @return list<HighlightGroup>|string
     */
    private function groupsAlong(array $line, array $additions): array|string
    {
        $groups = [];

        // Newest first, so the fragments a later merge restored join the additions of the older commit whose place they take.
        foreach (array_reverse($line) as $commit) {
            $paths = [...$additions[$commit] ?? [], ...$this->restoredAt($commit, $groups)];
            $ofCommit = [] === $paths ? [] : $this->groupsOf($commit, $paths);

            if (is_string($ofCommit)) {
                return $ofCommit;
            }

            $groups = [...$ofCommit, ...array_values(array_filter($groups, static fn (HighlightGroup $group): bool => $commit !== $group->placeOf))];
        }

        return $groups;
    }

    /**
     * @param list<HighlightGroup> $groups
     *
     * @return list<string>
     */
    private function restoredAt(string $commit, array $groups): array
    {
        $paths = [];

        foreach ($groups as $group) {
            $paths = $commit === $group->placeOf ? [...$paths, ...$group->paths] : $paths;
        }

        return $paths;
    }

    /**
     * @param list<string> $paths
     *
     * @return list<HighlightGroup>|string
     */
    private function groupsOf(string $commit, array $paths): array|string
    {
        $parents = $this->graph->parentsOf($commit);

        // Only a merge of two parents is taken apart, because a plain commit or an octopus merge has no one merged line to order by.
        return self::MERGE_PARENTS === count($parents) ? $this->groupsOfMerge($parents[0], $parents[1], $paths) : [new HighlightGroup($paths)];
    }

    /**
     * @param list<string> $paths
     *
     * @return list<HighlightGroup>|string
     */
    private function groupsOfMerge(string $first, string $merged, array $paths): array|string
    {
        $mergedLine = $this->graph->lineOf($merged);
        $held = $this->log->heldAtTheEndOf($mergedLine, $paths);
        $range = $this->graph->rangeOf($first, $merged);
        $broughtIn = $this->log->lastAdditionsOn($range, $held);
        $groups = $this->groupsAlong($range, $broughtIn);

        if (is_string($groups)) {
            return $groups;
        }

        // A fragment the merged parent held since before the fork is one the merge restores, so it waits for the place of the commit that added it there.
        foreach ($this->log->lastAdditionsOn($mergedLine, array_values(array_diff($held, ...array_values($broughtIn)))) as $adder => $restored) {
            $groups[] = new HighlightGroup($restored, $adder);
        }

        $firstLine = $this->graph->lineOf($first);
        $unplaced = $this->unplacedOn($firstLine, $groups);

        return null !== $unplaced ? $unplaced : [...$groups, ...$this->writtenBy(array_values(array_diff($paths, $held)), [...$firstLine, ...$mergedLine])];
    }

    /**
     * @param list<string>         $line
     * @param list<HighlightGroup> $groups
     */
    private function unplacedOn(array $line, array $groups): ?string
    {
        $onLine = array_flip($line);

        // Only the first-parent line the merge was made on leads back to the restored fragment's place; any other place would be a guess.
        foreach ($groups as $group) {
            if (null !== $group->placeOf && !isset($onLine[$group->placeOf])) {
                return 'a merge restored '.implode(' and ', $group->paths).', but the commit that added it on the merged branch is not on the first-parent line of the branch that merge was made on, so its place among the fragments is unknown: delete the fragment, or move its rows into a new fragment, in a later commit';
            }
        }

        return null;
    }

    /**
     * @param list<string> $written
     * @param list<string> $parentLines
     *
     * @return list<HighlightGroup>
     */
    private function writtenBy(array $written, array $parentLines): array
    {
        // Fragments the merge writes again are told apart, because one that either parent's line had added and deleted before is no newer for being written again.
        $writtenAgain = array_merge([], ...array_values($this->log->lastAdditionsOn($parentLines, $written)));

        return [] === $written ? [] : [new HighlightGroup($written, writtenAgain: $writtenAgain)];
    }
}
