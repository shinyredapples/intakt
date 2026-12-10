<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\LocalGitForge;

// Built and removed by child processes, because a tree whose absolute path exceeds the filesystem's limit is out of reach of PHP's file functions, which expand every path to an absolute one.
trait BuildsLockedDeepTrees
{
    private const string LOCKED_DEEP_TREE = 'for ((i=0;i<17;i++)); do mkdir "$1" && cd -P "$1" || exit 1; done; printf result > result.txt; chmod 0000 .';

    // 17 folders of 250 characters, so the innermost one, locked at 0000, lies beyond a 4096-byte path limit.
    private static function lockedDeepTreeIn(string $folder): string
    {
        $process = proc_open(['/bin/bash', '-c', self::LOCKED_DEEP_TREE, 'bash', str_repeat('d', 250)], [], $pipes, $folder);

        return is_resource($process) && 0 === proc_close($process) ? 'completed' : 'the locked tree beyond the path limit could not be built in '.$folder;
    }

    private static function removeDeepTree(string $directory): void
    {
        if ('' === $directory || !is_dir($directory)) {
            return;
        }

        foreach ([['/bin/chmod', '-R', 'u+rwx', '--', $directory], ['/bin/rm', '-rf', '--', $directory]] as $command) {
            $cleanup = proc_open($command, [], $pipes);

            if (is_resource($cleanup)) {
                proc_close($cleanup);
            }
        }
    }
}
