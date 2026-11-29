<?php

declare(strict_types=1);

namespace Intakt\Gates;

// Every fragment gets a key along the first-parent lines merges brought in, because a restored fragment's place lies on the line before its merge, so all reads of one head share its root and the lines read so far.
final readonly class HighlightLines
{
    private const array REGULAR_FILES = ['100644 blob ', '100755 blob '];

    private const int MERGE_PARENTS = 2;

    // Wide enough for any position, so a key's parts compare as text in the order of their numbers.
    private const int PART_WIDTH = 19;

    public function __construct(
        private ProcessRunner $runner,
        private string $root,
    ) {
    }

    public static function unreadableFinding(ProcessResult $result): string
    {
        return 'cannot read the history of '.HighlightFragments::DIRECTORY.'/: '.$result->firstErrorLine();
    }

    /**
     * @return array<string, int>|string
     */
    public function placesFrom(string $commit): array|string
    {
        $files = $this->filesAt($commit);

        if (is_string($files)) {
            return $files;
        }

        $log = $this->logOf($commit);

        if (is_string($log)) {
            return $log;
        }

        $keys = $this->keysIn([$this->lineOf($log, '')], $log->lastAdditionsOf($files));

        return is_string($keys) ? $keys : $this->placesOf($keys);
    }

    /**
     * @return list<string>|string
     */
    private function filesAt(string $commit): array|string
    {
        $committed = $this->runner->git(['ls-tree', '--full-name', '--format=%(objectmode) %(objecttype) %(path)', $commit, '--', HighlightFragments::DIRECTORY.'/'], $this->root);

        return $committed->succeeded() ? $this->committedFilesIn($committed->output) : self::unreadableFinding($committed);
    }

    private function logOf(string $range): HighlightLog|string
    {
        // --full-history --sparse, because git's default simplification drops from a range a merge whose tree its second parent already had, and with it the fragment that merge added to the first-parent line.
        $log = $this->runner->git(['log', '--first-parent', '--full-history', '--sparse', '--diff-merges=first-parent', '--no-renames', '--reverse', '--diff-filter=AT', '--name-only', '--format=%H', $range, '--', HighlightFragments::DIRECTORY.'/'], $this->root);

        return $log->succeeded() ? new HighlightLog($log->output) : self::unreadableFinding($log);
    }

    /**
     * @return array<string, string>
     */
    private function lineOf(HighlightLog $log, string $prefix): array
    {
        $line = [];

        foreach ($log->commits() as $position => $commit) {
            $line[$commit] = $prefix.str_pad((string) $position, self::PART_WIDTH, '0', STR_PAD_LEFT);
        }

        return $line;
    }

    /**
     * @param list<array<string, string>> $lines
     * @param array<string, list<string>> $additions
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
     * @return list<string>
     */
    private function committedFilesIn(string $output): array
    {
        $files = [];

        // Only a regular file counts: a folder, a gitlink or a symlink (git lists a symlink as a blob too) committed under a fragment's name would otherwise lend its place to a fragment written there again.
        foreach (explode("\n", $output) as $line) {
            foreach (self::REGULAR_FILES as $prefix) {
                if (str_starts_with($line, $prefix)) {
                    $files[] = substr($line, strlen($prefix));
                }
            }
        }

        return $files;
    }

    /**
     * @param list<array<string, string>> $lines
     * @param list<string>                $paths
     *
     * @return array<string, string>|string
     */
    private function keysAddedBy(array $lines, string $commit, array $paths): array|string
    {
        $key = $lines[0][$commit] ?? null;

        // The additions come from the log that made the line, so a commit missing from it means git answered two reads differently.
        if (null === $key) {
            return 'cannot read the history of '.HighlightFragments::DIRECTORY.'/: '.$commit.' is not on the first-parent line git listed';
        }

        $parents = $this->parentsOf($commit);

        if (is_string($parents)) {
            return $parents;
        }

        // A plain commit or an octopus merge has no one merged line to order its fragments by, so they keep one place.
        return self::MERGE_PARENTS === count($parents) ? $this->keysOfMerge($lines, new HighlightMerge($commit, $key, $parents[0], $parents[1]), $paths) : array_fill_keys($paths, $key);
    }

    /**
     * @return list<string>|string
     */
    private function parentsOf(string $commit): array|string
    {
        $listed = $this->runner->git(['rev-list', '--parents', '--max-count=1', $commit], $this->root);

        if (!$listed->succeeded()) {
            return self::unreadableFinding($listed);
        }

        $parents = array_slice(explode(' ', trim($listed->output)), 1);

        return [] === preg_grep(HighlightLog::COMMIT, $parents, PREG_GREP_INVERT) ? $parents : 'cannot read the history of '.HighlightFragments::DIRECTORY.'/: git rev-list gave no commit IDs for the parents of '.$commit;
    }

    /**
     * @param list<array<string, string>> $lines
     * @param list<string>                $paths
     *
     * @return array<string, string>|string
     */
    private function keysOfMerge(array $lines, HighlightMerge $merge, array $paths): array|string
    {
        $files = $this->filesAt($merge->merged);

        if (is_string($files)) {
            return $files;
        }

        $onParent = array_values(array_intersect($paths, $files));
        // A fragment the merged parent does not have is the merge's own, written when the merge was made, so it comes after what the merge brought in.
        $own = array_fill_keys(array_values(array_diff($paths, $onParent)), $merge->keyOfItsOwn(self::PART_WIDTH));
        $range = [] === $onParent ? null : $this->logOf($merge->first.'..'.$merge->merged);

        if (!$range instanceof HighlightLog) {
            return $range ?? $own;
        }

        $sinceFork = $range->lastAdditionsOf($onParent);
        $brought = $this->keysIn([$this->lineOf($range, $merge->key), ...$lines], $sinceFork);
        $restoring = array_values(array_diff($onParent, ...array_values($sinceFork)));
        $restored = is_string($brought) || [] === $restoring ? $brought : $this->keysRestored($lines, $merge, $restoring);

        return is_string($restored) ? $restored : [...$restored, ...$brought, ...$own];
    }

    /**
     * @param list<array<string, string>> $lines
     * @param list<string>                $paths
     *
     * @return array<string, string>|string
     */
    private function keysRestored(array $lines, HighlightMerge $merge, array $paths): array|string
    {
        // A fragment the merged parent holds without adding it since the fork is one the merge restores. It keeps the place of the commit that added it on the merged parent's line, because before the fork that commit is on a line the merge was made on too, so the fragment orders as if the branch had never deleted it. That whole line is read only then, because it is long.
        $log = $this->logOf($merge->merged);

        if (is_string($log)) {
            return $log;
        }

        $additions = $log->lastAdditionsOf($paths);
        $unplaced = array_values(array_diff($paths, ...array_values($additions)));
        $keys = [] === $unplaced ? [] : $this->unplacedFinding($unplaced[0], $merge);

        foreach ($additions as $adder => $added) {
            if (is_string($keys)) {
                return $keys;
            }

            $outer = $this->linesHolding($lines, $adder);
            $placed = [] === $outer ? $this->unplacedFinding($added[0], $merge) : $this->keysAddedBy($outer, $adder, $added);
            $keys = is_string($placed) ? $placed : [...$keys, ...$placed];
        }

        return $keys;
    }

    /**
     * @param list<array<string, string>> $lines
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
