<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Budget\UseCase\Drain\Fixtures;

// A process table whose listings alternate between empty and the folder it wraps, so the cleanup sees a group gone in one scan and present in the next as a transient unreadable entry can make it.
final class AlternatingProcessTable extends WrappedProcessTable
{
    public const string SCHEME = 'alternating';

    protected function listed(string $folder, array $entries): array
    {
        // The count lives beside the folder, because the stream layer builds a new wrapper for every listing.
        $counter = $folder.'.listings';
        $listings = (int) @file_get_contents($counter);
        file_put_contents($counter, (string) ($listings + 1));

        return 0 === $listings % 2 ? [] : $entries;
    }
}
