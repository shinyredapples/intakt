<?php

declare(strict_types=1);

namespace Intakt\Gates;

// A later change replaces an earlier one's row whatever their issue numbers, so the fragments need the order they reached the branch.
final readonly class HighlightHistory
{
    private const int UNBORN_HEAD = 1;

    private const array REGULAR_FILES = ['100644 blob ', '100755 blob '];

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

        if (is_string($files)) {
            return $files;
        }

        $lines = $this->linesOf($root, $commit);
        $groups = is_string($lines) ? $lines : $lines->groupsUpTo($commit, $files);

        return is_string($groups) ? $groups : HighlightOrder::ofGroups($groups);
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

    private function linesOf(string $root, string $commit): HighlightLines|string
    {
        $parents = $this->runner->git(['rev-list', '--parents', $commit], $root);
        $graph = $parents->succeeded() ? HighlightGraph::fromRevList($parents->output) : $this->unreadableFinding($parents);

        if (!$graph instanceof HighlightGraph) {
            return $graph ?? 'cannot read the history of '.HighlightFragments::DIRECTORY.'/: git rev-list gave no commit IDs for the parents of '.$commit;
        }

        // Without --first-parent, because the merged parents' lines are walked too; --full-history --sparse, because git's default simplification drops a merge whose tree its second parent already had, and with it the fragment that merge added to its first-parent line.
        $log = $this->runner->git(['log', '--full-history', '--sparse', '--diff-merges=first-parent', '--no-renames', '--diff-filter=ATD', '--raw', '--no-abbrev', '--format=%H', $commit, '--', HighlightFragments::DIRECTORY.'/'], $root);

        return $log->succeeded() ? new HighlightLines($graph, HighlightLog::fromRaw($log->output)) : $this->unreadableFinding($log);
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
}
