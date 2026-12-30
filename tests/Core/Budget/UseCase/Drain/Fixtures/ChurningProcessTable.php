<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Budget\UseCase\Drain\Fixtures;

// A process table in which every listing names one new pid that has no entry, so the cleanup meets another short-lived process gone before its status read in every scan, as on a busy host.
final class ChurningProcessTable extends WrappedProcessTable
{
    public const string SCHEME = 'churning';

    // Linux gives no pid above 4194304, so no process of the machine has these and signal zero finds none.
    private const int FIRST_PID = 4194400;

    protected function listed(string $folder, array $entries): array
    {
        // The count lives beside the folder, because the stream layer builds a new wrapper for every listing.
        $counter = $folder.'.listings';
        $listings = (int) @file_get_contents($counter);
        file_put_contents($counter, (string) ($listings + 1));

        return [...$entries, (string) (self::FIRST_PID + $listings)];
    }
}
