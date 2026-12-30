<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Budget\UseCase\Drain\Fixtures;

// A process table whose first listing, the one before the launch, is complete, and in which every other listing after it, from the cleanup's first on, leaves out the processes that came since. So the cleanup sees the deploy's processes gone in one scan and present in the next, as a transient unreadable entry can make it, while a process from before the launch stays known as one.
final class AlternatingProcessTable extends WrappedProcessTable
{
    public const string SCHEME = 'alternating';

    protected function listed(string $folder, array $entries): array
    {
        // Both files live beside the folder, because the stream layer builds a new wrapper for every listing.
        $beforeTheLaunch = $folder.'.before-the-launch';
        if (!is_file($beforeTheLaunch)) {
            file_put_contents($beforeTheLaunch, implode("\n", $entries));

            return $entries;
        }

        $counter = $folder.'.listings';
        $listings = (int) @file_get_contents($counter);
        file_put_contents($counter, (string) ($listings + 1));

        return 0 === $listings % 2
            ? array_values(array_intersect($entries, explode("\n", (string) file_get_contents($beforeTheLaunch))))
            : $entries;
    }
}
