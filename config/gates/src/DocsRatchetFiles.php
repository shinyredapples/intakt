<?php

declare(strict_types=1);

namespace Intakt\Gates;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

final readonly class DocsRatchetFiles
{
    /**
     * @return array<string, string>
     */
    public function inTree(string $root): array
    {
        $files = [];
        $directory = $root.'/'.rtrim(DocsRatchetList::DIRECTORY, '/');

        foreach (is_dir($directory) && !is_link($directory) ? $this->entriesUnder($directory) : [] as $entry) {
            $files[substr($entry->getPathname(), strlen($root) + 1)] = (string) file_get_contents($entry->getPathname());
        }

        $legacy = $root.'/'.DocsRatchetList::PATH;

        if (is_file($legacy) && !is_link($legacy)) {
            $files[DocsRatchetList::PATH] = (string) file_get_contents($legacy);
        }

        return $files;
    }

    // Because a failed read must not pass as a missing list, the tree is listed first and only a file it lacks counts as absent.
    /**
     * @return array<string, string>
     *
     * @throws ScopeFailure
     */
    public function onBranch(Workspace $workspace, string $mergeBase): array
    {
        $listed = $workspace->git(['ls-tree', '-r', '-z', '--name-only', $mergeBase, '--', DocsRatchetList::DIRECTORY, DocsRatchetList::PATH]);

        if (!$listed->succeeded()) {
            throw new ScopeFailure($listed->firstErrorLine());
        }

        $files = [];

        foreach (array_filter(explode("\0", $listed->output), static fn (string $path): bool => '' !== $path) as $path) {
            $shown = $workspace->git(['show', $mergeBase.':'.$path]);

            if (!$shown->succeeded()) {
                throw new ScopeFailure($shown->firstErrorLine());
            }

            $files[$path] = $shown->output;
        }

        return $files;
    }

    // Because a renamed page moves its file (decision 4 of #4464), git's rename detection names the pages whose entries on the target branch now belong to a new path.
    /**
     * @return array<string, string> the new path of each renamed page, keyed by its path on the target branch
     *
     * @throws ScopeFailure
     */
    public function renamedPages(Workspace $workspace, string $mergeBase): array
    {
        $diff = $workspace->git(['diff', '--name-status', '-z', '--no-color', '--no-ext-diff', '--find-renames', '--diff-filter=R', $mergeBase, '--']);

        if (!$diff->succeeded()) {
            throw new ScopeFailure($diff->firstErrorLine());
        }

        $renamed = [];

        foreach (array_chunk(explode("\0", rtrim($diff->output, "\0")), 3) as $record) {
            if (3 === count($record) && str_ends_with($record[1], '.md') && str_ends_with($record[2], '.md')) {
                $renamed[$record[1]] = $record[2];
            }
        }

        return $renamed;
    }

    /**
     * @return list<SplFileInfo>
     */
    private function entriesUnder(string $directory): array
    {
        $entries = [];

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)) as $entry) {
            if ($entry instanceof SplFileInfo && $entry->isFile() && !$entry->isLink()) {
                $entries[] = $entry;
            }
        }

        return $entries;
    }
}
