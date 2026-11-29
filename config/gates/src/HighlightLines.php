<?php

declare(strict_types=1);

namespace Intakt\Gates;

// Every fragment gets a key along the first-parent lines merges brought in, because a fragment a merge restores keeps its place on the line before that merge, so one key must order across all of them.
final readonly class HighlightLines
{
    private const int MERGE_PARENTS = 2;

    // Wide enough for any position, so a key's parts compare as text in the order of their numbers.
    private const int PART_WIDTH = 19;

    public function __construct(
        private HighlightGraph $graph,
        private HighlightLog $log,
    ) {
    }

    /**
     * @param list<string> $files
     *
     * @return array<string, int>|string
     */
    public function placesFrom(string $commit, array $files): array|string
    {
        $line = $this->graph->lineOf($commit);
        $keys = $this->keysIn([$this->keysOfLine($line, '')], $this->log->lastAdditionsOn($line, $files));

        return is_string($keys) ? $keys : $this->placesOf($keys);
    }

    /**
     * @param list<string> $line
     *
     * @return array<string, string>
     */
    private function keysOfLine(array $line, string $prefix): array
    {
        $keys = [];

        foreach ($line as $position => $commit) {
            $keys[$commit] = $prefix.str_pad((string) $position, self::PART_WIDTH, '0', STR_PAD_LEFT);
        }

        return $keys;
    }

    /**
     * @param non-empty-list<array<string, string>> $lines
     * @param array<string, list<string>>           $additions
     *
     * @return array<string, string>|string
     */
    private function keysIn(array $lines, array $additions): array|string
    {
        $keys = [];

        foreach ($additions as $commit => $paths) {
            $added = $this->keysAddedBy($lines, $commit, $paths);

            if (is_string($added)) {
                return $added;
            }

            $keys = [...$keys, ...$added];
        }

        return $keys;
    }

    /**
     * @param array<string, string> $keys
     *
     * @return array<string, int>
     */
    private function placesOf(array $keys): array
    {
        $ranks = array_values(array_unique($keys));
        sort($ranks, SORT_STRING);
        $rankOf = array_flip($ranks);
        $places = [];

        foreach ($keys as $path => $key) {
            $places[basename($path)] = $rankOf[$key];
        }

        return $places;
    }

    /**
     * @param non-empty-list<array<string, string>> $lines
     * @param list<string>                          $paths
     *
     * @return array<string, string>|string
     */
    private function keysAddedBy(array $lines, string $commit, array $paths): array|string
    {
        // The first line holds the commit, so its key is there; the lines after it are those it was merged into.
        $key = $lines[0][$commit] ?? '';
        $parents = $this->graph->parentsOf($commit);

        // A plain commit or an octopus merge has no one merged line to order its fragments by, so they keep one place.
        return self::MERGE_PARENTS === count($parents) ? $this->keysOfMerge($lines, new HighlightMerge($commit, $key, $parents[0], $parents[1]), $paths) : array_fill_keys($paths, $key);
    }

    /**
     * @param non-empty-list<array<string, string>> $lines
     * @param list<string>                          $paths
     *
     * @return array<string, string>|string
     */
    private function keysOfMerge(array $lines, HighlightMerge $merge, array $paths): array|string
    {
        $mergedLine = $this->graph->lineOf($merge->merged);
        $onParent = array_values(array_filter($paths, fn (string $path): bool => $this->log->holdsAtTheEnd($mergedLine, $path)));
        // A fragment the merged parent does not have is the merge's own, written when the merge was made, so it comes after what the merge brought in.
        $own = array_fill_keys(array_values(array_diff($paths, $onParent)), $merge->keyOfItsOwn(self::PART_WIDTH));

        if ([] === $onParent) {
            return $own;
        }

        $range = $this->graph->rangeOf($merge->first, $merge->merged);
        $sinceFork = $this->log->lastAdditionsOn($range, $onParent);
        $brought = $this->keysIn([$this->keysOfLine($range, $merge->key), ...$lines], $sinceFork);

        if (is_string($brought)) {
            return $brought;
        }

        $restoring = array_values(array_diff($onParent, ...array_values($sinceFork)));
        $restored = [] === $restoring ? [] : $this->keysRestored($lines, $merge, [$mergedLine, $restoring]);

        return is_string($restored) ? $restored : [...$restored, ...$brought, ...$own];
    }

    /**
     * @param non-empty-list<array<string, string>> $lines
     * @param array{list<string>, list<string>}     $restoring
     *
     * @return array<string, string>|string
     */
    private function keysRestored(array $lines, HighlightMerge $merge, array $restoring): array|string
    {
        [$mergedLine, $paths] = $restoring;
        // A fragment the merged parent holds without adding it since the fork is one the merge restores. It keeps the place of the commit that added it on the merged parent's line, because before the fork that commit is on a line the merge was made on too, so the fragment orders as if the branch had never deleted it.
        $additions = $this->log->lastAdditionsOn($mergedLine, $paths);
        $keys = [];

        foreach ($additions as $adder => $added) {
            $outer = $this->linesHolding($lines, $adder);
            $placed = [] === $outer ? $this->unplacedFinding($added[0], $merge) : $this->keysAddedBy($outer, $adder, $added);

            if (is_string($placed)) {
                return $placed;
            }

            $keys = [...$keys, ...$placed];
        }

        return $keys;
    }

    /**
     * @param non-empty-list<array<string, string>> $lines
     *
     * @return list<array<string, string>>
     */
    private function linesHolding(array $lines, string $commit): array
    {
        foreach ($lines as $depth => $line) {
            if (array_key_exists($commit, $line)) {
                return array_slice($lines, $depth);
            }
        }

        return [];
    }

    private function unplacedFinding(string $path, HighlightMerge $merge): string
    {
        return $path.' is restored by merge '.$merge->commit.', but the commit that added it on the merged parent\'s first-parent line is not on the first-parent line the merge was made on, so its place is unknown: add it again in a commit of its own, or keep it deleted';
    }
}
