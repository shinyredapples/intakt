<?php

declare(strict_types=1);

namespace Intakt\Gates;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use UnexpectedValueException;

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
        $malformed = $this->malformedFolderAt($folder);

        if (null !== $malformed) {
            return [$malformed => ''];
        }

        $files = $this->underFolder($folder);

        // A split tree is read as split only, so its leftover ratchet/docs.json is never opened and cannot block the gate.
        if ([] === $files) {
            return $this->legacyAt($workspace->root.'/'.DocsRatchetList::PATH);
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

        // Because a recursive listing never names an empty folder, the legacy path is also listed on its own: a folder there is no list file.
        $legacy = $workspace->git(['ls-tree', '-z', $mergeBase, '--', DocsRatchetList::PATH]);

        if (!$legacy->succeeded()) {
            throw new ScopeFailure($legacy->firstErrorLine());
        }

        $modes = $this->modesOf($listed->output, $folder) + $this->modesOf($legacy->output, $folder);

        // Because a recursive listing names a folder only by its files, an entry at a folder's own path is no folder, and like a linked folder in the working tree it is malformed.
        if (isset($modes[$parent])) {
            return [DocsRatchetList::PATH => ''];
        }

        if (isset($modes[$folder])) {
            return [DocsRatchetList::CLEANUP_PATH => ''];
        }

        $modes = $this->toRead($modes);

        // Because a recursive listing names a folder only by its files, files under the legacy path mean a folder there, which is no list file.
        if ([] !== array_filter(array_keys($modes), static fn (string $path): bool => str_starts_with($path, DocsRatchetList::PATH.'/'))) {
            return [DocsRatchetList::PATH => ''];
        }

        $files = [];

        foreach ($modes as $path => $mode) {
            $files[$path] = $this->contentsAt($workspace, $mergeBase.':'.$path, $mode);
        }

        return $files;
    }

    // A linked folder is never followed and a plain file is no folder, so the list either would hold reads as one empty file and is malformed.
    private function malformedFolderAt(string $folder): ?string
    {
        if (is_link(dirname($folder))) {
            return DocsRatchetList::PATH;
        }

        if (is_link($folder) || (file_exists($folder) && !is_dir($folder))) {
            return DocsRatchetList::CLEANUP_PATH;
        }

        return null;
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
            static fn (string $path): bool => in_array($path, [dirname($folder), $folder, DocsRatchetList::PATH], true) || str_starts_with($path, DocsRatchetList::DIRECTORY) || str_starts_with($path, DocsRatchetList::PATH.'/'),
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
            return array_filter($modes, static fn (string $path): bool => DocsRatchetList::PATH !== $path && !str_starts_with($path, DocsRatchetList::PATH.'/'), ARRAY_FILTER_USE_KEY);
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

        if (!is_dir($folder)) {
            return $files;
        }

        // Because a folder that cannot be listed must not pass as a shorter list, it fails the gate with a named reason.
        try {
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS)) as $entry) {
                if ($entry instanceof SplFileInfo) {
                    $files[DocsRatchetList::DIRECTORY.substr($entry->getPathname(), strlen($folder) + 1)] = $this->contentsOf($entry);
                }
            }
        } catch (UnexpectedValueException $failure) {
            throw new ScopeFailure(DocsRatchetList::DIRECTORY.': unreadable ('.$failure->getMessage().'); make every folder in it readable', previous: $failure);
        }

        return $files;
    }

    // A folder or a link in place of the legacy file is no list file, so like on the target branch it is malformed rather than absent.
    /**
     * @return array<string, string>
     */
    private function legacyAt(string $path): array
    {
        $legacy = new SplFileInfo($path);

        if ($legacy->isLink() || $legacy->isDir()) {
            return [DocsRatchetList::PATH => ''];
        }

        return $legacy->isFile() ? [DocsRatchetList::PATH => $this->contentsOf($legacy)] : [];
    }

    // A link is never followed and a special file such as a FIFO is never opened, so either reads as an empty file and makes the list malformed.
    private function contentsOf(SplFileInfo $file): string
    {
        return $file->isLink() || !$file->isFile() ? '' : (string) file_get_contents($file->getPathname());
    }
}
