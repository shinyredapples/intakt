<?php

declare(strict_types=1);

namespace Intakt\Gates;

// A later change replaces an earlier one's row whatever their issue numbers, so the fragments need the order they reached the branch.
final readonly class HighlightHistory
{
    private const int UNBORN_HEAD = 1;

    private const array REGULAR_FILES = ['100644 blob ', '100755 blob '];

    private const int MERGE_PARENTS = 2;

    public function __construct(
        private ProcessRunner $runner = new ProcessRunner(),
    ) {
    }

    public function orderOn(string $root): HighlightOrder|string
    {
        // First-parent history, because on the main branch a merge or squash commit adds a change's fragment when it is merged; a merge that adds several is read further, along its merged parent's own first-parent history.
        $head = file_exists($root.'/.git') ? $this->runner->git(['rev-parse', '--verify', '--quiet', 'HEAD'], $root) : null;

        // With --quiet, exit status 1 is a branch without commits; any other failure is history git cannot read.
        if (!$head instanceof ProcessResult || self::UNBORN_HEAD === $head->exitCode) {
            return new HighlightOrder();
        }

        $unreadable = $this->unreadableHistoryFinding($root, $head);

        if (null !== $unreadable) {
            return $unreadable;
        }

        // Every later read names the commit HEAD resolved to, so a branch moved between two reads cannot mix two heads.
        $commit = trim($head->output);

        if (1 !== preg_match(HighlightLog::COMMIT, $commit)) {
            return 'cannot read the history of '.HighlightFragments::DIRECTORY.'/: git rev-parse gave no commit ID for HEAD';
        }

        $files = $this->filesAt($root, $commit);
        $additions = is_string($files) ? $files : $this->additionsIn($root, $commit, $files);
        $groups = is_string($additions) ? $additions : $this->groupsIn($root, $additions);

        return is_string($groups) ? $groups : new HighlightOrder($this->placesOf($groups));
    }

    private function unreadableHistoryFinding(string $root, ProcessResult $head): ?string
    {
        if (!$head->succeeded()) {
            return $this->unreadableFinding($head);
        }

        return $this->shallowHistoryFinding($root);
    }

    /**
     * @return list<string>|string
     */
    private function filesAt(string $root, string $commit): array|string
    {
        $committed = $this->runner->git(['ls-tree', '--full-name', '--format=%(objectmode) %(objecttype) %(path)', $commit, '--', HighlightFragments::DIRECTORY.'/'], $root);

        return $committed->succeeded() ? $this->committedFilesIn($committed->output) : $this->unreadableFinding($committed);
    }

    /**
     * @param list<string> $files
     *
     * @return array<string, list<string>>|string
     */
    private function additionsIn(string $root, string $range, array $files): array|string
    {
        // --full-history --sparse, because git's default simplification drops from a range a merge whose tree its second parent already had, and with it the fragment that merge added to the first-parent line.
        $log = $this->runner->git(['log', '--first-parent', '--full-history', '--sparse', '--diff-merges=first-parent', '--no-renames', '--reverse', '--diff-filter=AT', '--name-only', '--format=%H', $range, '--', HighlightFragments::DIRECTORY.'/'], $root);

        return $log->succeeded() ? new HighlightLog($log->output)->lastAdditionsOf($files) : $this->unreadableFinding($log);
    }

    // Each group maps a path to the number of groups it spans from that one on, since a fragment a merge holds from before its fork has no one place among the merge's others.
    /**
     * @param array<string, list<string>> $additions
     *
     * @return list<array<string, int>>|string
     */
    private function groupsIn(string $root, array $additions): array|string
    {
        $groups = [];

        foreach ($additions as $commit => $paths) {
            $ordered = 1 === count($paths) ? [$this->oneGroupOf($paths)] : $this->groupsOfMerge($root, $commit, $paths);

            if (is_string($ordered)) {
                return $ordered;
            }

            array_push($groups, ...$ordered);
        }

        return $groups;
    }

    /**
     * @param list<array<string, int>> $groups
     *
     * @return array<string, array{int, int}>
     */
    private function placesOf(array $groups): array
    {
        $places = [];

        foreach ($groups as $position => $group) {
            foreach ($group as $path => $span) {
                $places[basename($path)] = [$position, $position + $span - 1];
            }
        }

        return $places;
    }

    /**
     * @param list<string> $paths
     *
     * @return array<string, int>
     */
    private function oneGroupOf(array $paths): array
    {
        return array_fill_keys($paths, 1);
    }

    private function unreadableFinding(ProcessResult $result): string
    {
        return 'cannot read the history of '.HighlightFragments::DIRECTORY.'/: '.$result->firstErrorLine();
    }

    // A shallow clone hides the commits that added the older fragments, which would quietly reorder them.
    private function shallowHistoryFinding(string $root): ?string
    {
        $shallow = $this->runner->git(['rev-parse', '--is-shallow-repository'], $root);

        if (!$shallow->succeeded()) {
            return $this->unreadableFinding($shallow);
        }

        return 'false' === trim($shallow->output) ? null : 'the history of '.HighlightFragments::DIRECTORY.'/ is shallow, so the order its fragments were merged in is unknown: fetch the full history (git fetch --unshallow)';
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
     * @param list<string> $paths
     *
     * @return list<array<string, int>>|string
     */
    private function groupsOfMerge(string $root, string $commit, array $paths): array|string
    {
        $parents = $this->parentsOf($root, $commit);

        if (is_string($parents)) {
            return $parents;
        }

        // A plain commit or an octopus merge has no one merged line to order its fragments by, so they keep one place.
        return self::MERGE_PARENTS === count($parents) ? $this->groupsOfTwoParents($root, $parents, $paths) : [$this->oneGroupOf($paths)];
    }

    /**
     * @return list<string>|string
     */
    private function parentsOf(string $root, string $commit): array|string
    {
        $listed = $this->runner->git(['rev-list', '--parents', '--max-count=1', $commit], $root);

        if (!$listed->succeeded()) {
            return $this->unreadableFinding($listed);
        }

        $parents = array_slice(explode(' ', trim($listed->output)), 1);

        return [] === preg_grep(HighlightLog::COMMIT, $parents, PREG_GREP_INVERT) ? $parents : 'cannot read the history of '.HighlightFragments::DIRECTORY.'/: git rev-list gave no commit IDs for the parents of '.$commit;
    }

    /**
     * @param list<string> $parents
     * @param list<string> $paths
     *
     * @return list<array<string, int>>|string
     */
    private function groupsOfTwoParents(string $root, array $parents, array $paths): array|string
    {
        $files = $this->filesAt($root, $parents[1]);
        $onParent = is_string($files) ? [] : array_values(array_intersect($paths, $files));
        $additions = is_string($files) ? $files : $this->additionsIn($root, $parents[0].'..'.$parents[1], $onParent);
        $brought = is_string($additions) ? $additions : $this->groupsIn($root, $additions);

        if (is_string($brought)) {
            return $brought;
        }

        // A fragment the merged parent does not have is the merge's own, written when the merge was made, so it comes after what the merge brought in.
        $own = array_values(array_diff($paths, $onParent));
        $groups = [] === $own ? $brought : [...$brought, $this->oneGroupOf($own)];
        // A fragment the merged parent has without adding it since the fork dates from before both lines, so nothing says where it stands among the merge's others: it spans all of them, and their own order stays.
        $undated = array_values(array_diff($onParent, ...array_values($additions)));

        return [] === $undated ? $groups : $this->withUndated($groups, $undated);
    }

    /**
     * @param list<array<string, int>> $groups
     * @param list<string>             $undated
     *
     * @return list<array<string, int>>
     */
    private function withUndated(array $groups, array $undated): array
    {
        $groups = [] === $groups ? [[]] : $groups;
        $groups[0] += array_fill_keys($undated, count($groups));

        return $groups;
    }
}
