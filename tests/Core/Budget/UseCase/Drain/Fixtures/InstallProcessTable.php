<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Budget\UseCase\Drain\Fixtures;

// The machine's process table without the processes no one started from this install, because the cleanup trusts no scan in which any process of the machine vanished or began a session, so on a machine that starts processes all the time (a CI job with parallel test workers) every result would be not cleaned up.
final class InstallProcessTable extends WrappedProcessTable
{
    public const string SCHEME = 'install';

    // Each test's install has a cache folder of its own and every process inherits it, so its value tells the install's processes apart also after they left the group or the session.
    private const string OF_THE_INSTALL = 'APP_CACHE_DIR';

    protected function listed(string $folder, array $entries): array
    {
        return array_values(array_filter($entries, fn (string $entry): bool => ctype_digit($entry) && $this->isOfTheInstall($folder, $entry)));
    }

    private function isOfTheInstall(string $folder, string $pid): bool
    {
        $environment = $this->environmentOf($folder, $pid);

        // A zombie has no environment left (its file is empty or cannot be opened, by kernel version), so the one of the parent that has not reaped it counts.
        return $this->namesTheInstall('' === $environment ? $this->environmentOf($folder, $this->parentOf($folder, $pid)) : $environment);
    }

    private function environmentOf(string $folder, string $pid): string
    {
        return (string) @file_get_contents($folder.'/'.$pid.'/environ');
    }

    private function parentOf(string $folder, string $pid): string
    {
        return 1 === preg_match('/^\d+ \(.*\) \S (\d+) /s', (string) @file_get_contents($folder.'/'.$pid.'/stat'), $fields) ? $fields[1] : '0';
    }

    private function namesTheInstall(string $environment): bool
    {
        return in_array(self::OF_THE_INSTALL.'='.getenv(self::OF_THE_INSTALL), explode("\0", $environment), true);
    }
}
