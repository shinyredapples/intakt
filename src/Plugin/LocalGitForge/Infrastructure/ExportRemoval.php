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

        if (is_dir($directory) && !is_link($directory)) {
            $this->removeWithTools($directory);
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

    // A tree deeper than the filesystem's path limit cannot be reached by PHP's absolute paths (ZTS builds expand relative ones too), but the system's chmod and rm walk it folder by folder. Links below are not followed by either.
    private function removeWithTools(string $directory): void
    {
        foreach ([['/bin/chmod', '-R', 'u+rwx', '--', $directory], ['/bin/rm', '-rf', '--', $directory]] as $command) {
            $process = @proc_open($command, [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes);

            if (is_resource($process)) {
                proc_close($process);
            }
        }
    }
}
