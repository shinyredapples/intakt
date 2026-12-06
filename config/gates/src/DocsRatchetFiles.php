<?php

declare(strict_types=1);

namespace Intakt\Gates;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

final readonly class DocsRatchetFiles
{
    /**
     * @return array<string, string> the content of each list file by repository path
     */
    public function inTree(string $root): array
    {
        $files = [];
        $directory = $root.'/'.rtrim(DocsRatchetList::DIRECTORY, '/');

        if (is_dir($directory) && !is_link($directory)) {
            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS));

            foreach ($iterator as $file) {
                $path = substr((string) $file, strlen($root) + 1);

                if (is_file((string) $file) && !is_link((string) $file)) {
                    $files[$path] = (string) file_get_contents((string) $file);
                }
            }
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
}
