<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\Contract;

// The subject the watcher writes on each state line of a pull request, kept here because the dashboard keys a line written before lines had a subject by the same name.
final readonly class WatcherLineSubject
{
    // Length-prefixed, so no project name can run into a change id.
    public static function of(string $project, string $change): string
    {
        return 'watch:'.strlen($project).':'.$project.':'.$change;
    }
}
