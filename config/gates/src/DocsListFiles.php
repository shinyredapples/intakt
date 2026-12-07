<?php

declare(strict_types=1);

namespace Intakt\Gates;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

final readonly class DocsListFiles
{
    private const array REGULAR_FILE_MODES = ['100644', '100755'];

    // Because the list files are keyed by repository path, a tree without a list gives an empty array.
    /**
     * @return array<string, string>
     */
    public function inWorkingTree(Workspace $workspace): array
    {
        // Without the trailing slash, since is_link() follows a link named with one.
        $folder = $workspace->root.'/'.rtrim(DocsRatchetList::DIRECTORY, '/');

        // A linked folder is never followed, so the list it would hold reads as one empty file and is malformed.
        if (is_link(dirname($folder))) {
            return [DocsRatchetList::PATH => ''];
        }

        if (is_link($folder)) {
            return [DocsRatchetList::CLEANUP_PATH => ''];
        }

        $files = $this->underFolder($folder);
        $legacy = new SplFileInfo($workspace->root.'/'.DocsRatchetList::PATH);

        // A split tree is read as split only, so its leftover ratchet/docs.json is never opened and cannot block the gate.
        if ([] === $files && $legacy->isFile()) {
            $files[DocsRatchetList::PATH] = $this->contentsOf($legacy);
        }

        ksort($files);

        return $files;
    }

    // Because a failed read must not pass as a missing list, the tree is listed first and only files it lacks count as absent.
    /**
     * @return array<string, string>
     */
    public function atBase(Workspace $workspace, string $mergeBase): array
    {
        $folder = rtrim(DocsRatchetList::DIRECTORY, '/');
        $parent = dirname($folder);
        // Without a trailing slash, since Git lists a linked or plain-file folder only under its bare path.
        $listed = $workspace->git(['ls-tree', '-r', '-z', $mergeBase, '--', $parent, $folder, DocsRatchetList::PATH]);

        if (!$listed->succeeded()) {
            throw new ScopeFailure($listed->firstErrorLine());
        }

        $modes = $this->modesOf($listed->output, $folder);

        // Because a recursive listing names a folder only by its files, an entry at a folder's own path is no folder, and like a linked folder in the working tree it is malformed.
        if (isset($modes[$parent])) {
            return [DocsRatchetList::PATH => ''];
        }

        if (isset($modes[$folder])) {
            return [DocsRatchetList::CLEANUP_PATH => ''];
        }

        $files = [];

        foreach ($this->toRead($modes) as $path => $mode) {
            $files[$path] = $this->contentsAt($workspace, $mergeBase.':'.$path, $mode);
        }

        return $files;
    }

    /**
     * @return array<string, string>
     */
    private function modesOf(string $listing, string $folder): array
    {
        $modes = [];

        foreach (array_filter(explode("\0", $listing), static fn (string $entry): bool => '' !== $entry) as $entry) {
            [$meta, $path] = explode("\t", $entry, 2) + [1 => ''];
            $modes[$path] = explode(' ', $meta, 2)[0];
        }

        // Because the parent folder's pathspec also lists the other gates' ratchet files, only this list's paths are kept.
        return array_filter(
            $modes,
            static fn (string $path): bool => in_array($path, [dirname($folder), $folder, DocsRatchetList::PATH], true) || str_starts_with($path, DocsRatchetList::DIRECTORY),
            ARRAY_FILTER_USE_KEY,
        );
    }

    // A split target branch is read as split only, so its leftover ratchet/docs.json is never fetched and cannot block the comparison.
    /**
     * @param array<string, string> $modes
     *
     * @return array<string, string>
     */
    private function toRead(array $modes): array
    {
        if ([] !== array_filter(array_keys($modes), static fn (string $path): bool => str_starts_with($path, DocsRatchetList::DIRECTORY))) {
            unset($modes[DocsRatchetList::PATH]);
        }

        return $modes;
    }

    // Because the working tree never follows a link either, an entry that is no regular file reads as empty and so as malformed.
    private function contentsAt(Workspace $workspace, string $object, string $mode): string
    {
        if (!in_array($mode, self::REGULAR_FILE_MODES, true)) {
            return '';
        }

        $shown = $workspace->git(['show', $object]);

        if (!$shown->succeeded()) {
            throw new ScopeFailure($shown->firstErrorLine());
        }

        return $shown->output;
    }

    /**
     * @return array<string, string>
     */
    private function underFolder(string $folder): array
    {
        $files = [];

        if (is_dir($folder)) {
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS)) as $entry) {
                if ($entry instanceof SplFileInfo) {
                    $files[DocsRatchetList::DIRECTORY.substr($entry->getPathname(), strlen($folder) + 1)] = $this->contentsOf($entry);
                }
            }
        }

        return $files;
    }

    // A link is never followed, so it reads as an empty file and makes the list malformed.
    private function contentsOf(SplFileInfo $file): string
    {
        return $file->isLink() ? '' : (string) file_get_contents($file->getPathname());
    }
}
