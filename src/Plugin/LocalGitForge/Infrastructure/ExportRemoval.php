<?php

declare(strict_types=1);

namespace Intakt\Plugin\LocalGitForge\Infrastructure;

use Symfony\Component\Filesystem\Exception\IOExceptionInterface;
use Symfony\Component\Filesystem\Filesystem;

// Removes a commit's export after the work in it, which may have left a folder its owner cannot list or empty (a probe, a Composer plugin), so every folder is made writable and searchable first. Never throws, because it runs after the work and must not replace the work's result or failure; what still cannot be removed stays in the temp folder.
final readonly class ExportRemoval
{
    public function of(string $directory): void
    {
        $this->openFoldersBelow($directory);

        try {
            new Filesystem()->remove($directory);
            // Boundary: a leftover stays for the temp folder's own cleanup, because a failed removal must not replace the result of the work that just ended.
        } catch (IOExceptionInterface) {
        }
    }

    // Links are not followed, because chmod() would change the file a link points to, outside the export.
    private function openFoldersBelow(string $folder): void
    {
        if (is_link($folder) || !is_dir($folder)) {
            return;
        }

        @chmod($folder, 0o700);

        $entries = @scandir($folder);

        foreach (false === $entries ? [] : $entries as $entry) {
            if ('.' !== $entry && '..' !== $entry) {
                $this->openFoldersBelow($folder.'/'.$entry);
            }
        }
    }
}
