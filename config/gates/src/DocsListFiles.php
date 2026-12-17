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
    public function __construct(private TreeFiles $tree = new TreeFiles())
    {
    }

    // Because the list files are keyed by repository path, a tree without a list gives an empty array.
    /**
     * @return array<string, string>
     */
    public function inWorkingTree(Workspace $workspace): array
    {
        // Without the trailing slash, since is_link() follows a link named with one.
        $folder = $workspace->root.'/'.rtrim(DocsRatchetList::DIRECTORY, '/');

        if ($this->isNoFolder($folder)) {
            return [DocsRatchetList::CLEANUP_PATH => ''];
        }

        $files = $this->underFolder($folder);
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
        $entries = $this->tree->listed($workspace, $mergeBase, [$parent]);

        // Because a recursive listing names a folder only by its files, an entry at a folder's own path is no folder, and like a linked folder in the working tree it is malformed.
        if (isset($entries[$parent]) || isset($entries[$folder])) {
            return [DocsRatchetList::CLEANUP_PATH => ''];
        }

        // Because the parent folder's pathspec also lists the other gates' ratchet files, only this list's files are read.
        $split = array_filter($entries, static fn (string $path): bool => str_starts_with($path, DocsRatchetList::DIRECTORY), ARRAY_FILTER_USE_KEY);

        return [] === $split ? $this->legacyAtBase($workspace, $mergeBase, $entries[DocsLegacyBaseFile::PATH] ?? null) : $this->tree->contents($workspace, $split);
    }

    // A target branch that has not split the list yet still holds the shared file, so a change is compared with it until the split lands there.
    /**
     * @param ?array{mode: string, object: string, size: ?int} $listed
     *
     * @return array<string, string>
     */
    private function legacyAtBase(Workspace $workspace, string $mergeBase, ?array $listed): array
    {
        $folder = rtrim(DocsRatchetList::DIRECTORY, '/');
        // Because a recursive listing never names an empty folder, both paths are listed on their own: an empty list folder lacks its cleanup file, and a folder at the shared file's path, empty or not, is no list file.
        $entries = $this->tree->entriesAt($workspace, $mergeBase, [$folder, DocsLegacyBaseFile::PATH]);
        $entry = $entries[DocsLegacyBaseFile::PATH] ?? null;

        if (isset($entries[$folder])) {
            return [DocsRatchetList::CLEANUP_PATH => ''];
        }

        // Because both listings read the same commit, a shared file one names and the other lacks or names otherwise is a failed read, not a missing list.
        if ($listed !== $entry && TreeFiles::FOLDER_MODE !== ($entry['mode'] ?? null)) {
            throw new ScopeFailure(DocsLegacyBaseFile::PATH.': the two listings of the target branch disagree');
        }

        if (null === $entry) {
            return [];
        }

        return TreeFiles::FOLDER_MODE === $entry['mode'] ? [DocsLegacyBaseFile::PATH => ''] : $this->tree->contents($workspace, [DocsLegacyBaseFile::PATH => $entry]);
    }

    // A linked folder is never followed and a plain file is no folder, so the list either would hold reads as one empty file and is malformed.
    private function isNoFolder(string $folder): bool
    {
        return is_link(dirname($folder)) || is_link($folder) || (file_exists($folder) && !is_dir($folder));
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

    // A link is never followed and a special file such as a FIFO is never opened, so either reads as an empty file and makes the list malformed.
    private function contentsOf(SplFileInfo $file): string
    {
        return $file->isLink() || !$file->isFile() ? '' : (string) file_get_contents($file->getPathname());
    }
}
