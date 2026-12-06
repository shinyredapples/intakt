<?php

declare(strict_types=1);

namespace Intakt\Gates;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

final readonly class DocsRatchetFiles
{
    private const string LINK_MODE = '120000';

    /**
     * @return array<string, string>
     */
    public function inTree(string $root): array
    {
        $files = [];
        $directory = $root.'/'.rtrim(DocsRatchetList::DIRECTORY, '/');

        foreach (is_dir($directory) && !is_link($directory) ? $this->entriesUnder($directory) : [] as $path => $contents) {
            $files[substr($path, strlen($root) + 1)] = $contents;
        }

        $legacy = $root.'/'.DocsRatchetList::PATH;

        if (is_file($legacy) && !is_link($legacy)) {
            $files[DocsRatchetList::PATH] = (string) file_get_contents($legacy);
        }

        return $files;
    }

    // Because the comparison with the target branch reports a missing merge base or a failed listing itself, either one reads here as not split.
    public function splitOnBranch(Workspace $workspace): bool
    {
        $mergeBase = $workspace->hasGit() ? $workspace->mergeBase() : null;

        if (null === $mergeBase) {
            return false;
        }

        $listed = $workspace->git(['ls-tree', '-r', '-z', '--name-only', $mergeBase, '--', DocsRatchetList::DIRECTORY]);

        return $listed->succeeded() && '' !== $listed->output;
    }

    // Because a failed read must not pass as a missing list, the tree is listed first and only a file it lacks counts as absent.
    /**
     * @return array<string, string>
     *
     * @throws ScopeFailure
     */
    public function onBranch(Workspace $workspace, string $mergeBase): array
    {
        $listed = $workspace->git(['ls-tree', '-r', '-z', '--format=%(objectmode) %(path)', $mergeBase, '--', DocsRatchetList::DIRECTORY, DocsRatchetList::PATH]);

        if (!$listed->succeeded()) {
            throw new ScopeFailure($listed->firstErrorLine());
        }

        $files = [];

        foreach (array_filter(explode("\0", $listed->output), static fn (string $record): bool => '' !== $record) as $record) {
            [$mode, $path] = explode(' ', $record, 2) + [1 => ''];

            if (self::LINK_MODE === $mode) {
                $files[$path] = '';

                continue;
            }

            $shown = $workspace->git(['show', $mergeBase.':'.$path]);

            if (!$shown->succeeded()) {
                throw new ScopeFailure($shown->firstErrorLine());
            }

            $files[$path] = $shown->output;
        }

        return $files;
    }

    /**
     * @param list<string> $paths
     *
     * @return list<string>
     *
     * @throws ScopeFailure
     */
    public function presentOnBranch(Workspace $workspace, string $mergeBase, array $paths): array
    {
        if ([] === $paths) {
            return [];
        }

        $listed = $workspace->git(['ls-tree', '-r', '-z', '--name-only', $mergeBase, '--', ...$paths]);

        if (!$listed->succeeded()) {
            throw new ScopeFailure($listed->firstErrorLine());
        }

        return array_values(array_intersect($paths, explode("\0", $listed->output)));
    }

    /**
     * @param list<string> $paths
     *
     * @return array<string, string>
     *
     * @throws ScopeFailure
     */
    public function textsOnBranch(Workspace $workspace, string $mergeBase, array $paths): array
    {
        $texts = [];

        foreach ($this->presentOnBranch($workspace, $mergeBase, $paths) as $path) {
            $shown = $workspace->git(['show', $mergeBase.':'.$path]);

            if (!$shown->succeeded()) {
                throw new ScopeFailure($shown->firstErrorLine());
            }

            $texts[$path] = $shown->output;
        }

        return $texts;
    }

    // Because the target branch stores a link's target as its contents, a link reads as an empty file here, so it is malformed on both sides alike.
    /**
     * @return array<string, string>
     */
    private function entriesUnder(string $directory): array
    {
        $entries = [];

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)) as $entry) {
            if ($entry instanceof SplFileInfo && ($entry->isLink() || $entry->isFile())) {
                $entries[$entry->getPathname()] = $entry->isLink() ? '' : (string) file_get_contents($entry->getPathname());
            }
        }

        return $entries;
    }
}
