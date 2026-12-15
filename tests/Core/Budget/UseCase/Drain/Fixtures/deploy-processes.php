<?php

declare(strict_types=1);

use Doctrine\DBAL\Connection;
use Intakt\Core\Budget\UseCase\Drain\DeployEnd;
use Intakt\Core\Budget\UseCase\Drain\DeployProcesses;
use Intakt\Kernel;
use Symfony\Component\Clock\MonotonicClock;
use Symfony\Component\Dotenv\Dotenv;

// A process of the install for DeployProcessesOnTheInstallTest: it boots the kernel on the install's database and runs one local stand-in deploy command (--scenario=succeeded|launch-failed|failed|early-leader|dash-led|stopped) under the supervisor, writing the stand-in's files to --folder, and reports what it saw. No command calls the supervisor yet, so the container has dropped it and the harness builds it on the clock the supervisor asks for.
require dirname(__DIR__, 6).'/vendor/autoload.php';

new Dotenv()->bootEnv(dirname(__DIR__, 6).'/.env');

$kernel = new Kernel('test', false);
$kernel->boot();
$services = $kernel->getContainer()->get('test.service_container');
$options = getopt('', ['scenario:', 'folder:']);
assert(false !== $options && is_string($options['scenario'] ?? null) && is_string($options['folder'] ?? null));
$scenario = $options['scenario'];
$folder = $options['folder'];
$childFile = $folder.'/child.pid';

$isLive = static function (int $pid): bool {
    $stat = $pid > 0 ? @file_get_contents(sprintf('/proc/%d/stat', $pid)) : false;

    return false !== $stat && !str_starts_with(substr($stat, (int) strrpos($stat, ')')), ') Z ');
};

$connection = $services->get(Connection::class);
assert($connection instanceof Connection);
printf("install: %s, budget_owner_hold %s\n", $connection->getDatabasePlatform()::class, $connection->createSchemaManager()->tablesExist(['budget_owner_hold']) ? 'present' : 'missing');

$stopRequested = static fn (): bool => false;
$command = match ($scenario) {
    'succeeded' => ['sh', '-c', 'exit 0'],
    'launch-failed' => ['intakt-no-such-program'],
    'failed' => ['sh', '-c', 'sleep 60 & echo $! > "$1/child.pid"; exit 3', 'deploy', $folder],
    'early-leader' => ['sh', '-c', 'sleep 60 & echo $! > "$1/child.pid"; exit 0', 'deploy', $folder],
    'dash-led' => ['--version', 'x'],
    'stopped' => ['sh', '-c', 'sleep 60 & echo $! > "$1/child.pid"; wait', 'deploy', $folder],
    default => throw new InvalidArgumentException('Unknown scenario '.$scenario),
};

if ('dash-led' === $scenario) {
    mkdir($folder.'/bin');
    file_put_contents($folder.'/bin/--version', sprintf("#!/bin/sh\necho ran \"\$@\" > %s/out\n", $folder));
    chmod($folder.'/bin/--version', 0o755);
    putenv('PATH='.$folder.'/bin:'.getenv('PATH'));
}

// Asks for the stop only once the descendant is seen running, so the report proves it was there before the cleanup began.
if ('stopped' === $scenario) {
    $stopRequested = static function () use ($childFile, $isLive): bool {
        $child = (int) @file_get_contents($childFile);

        if (!$isLive($child)) {
            return false;
        }

        echo "descendant: running while the deploy runs\n";

        return true;
    };
}

$end = new DeployProcesses(new MonotonicClock())->run($command, $stopRequested);
assert($end instanceof DeployEnd);
printf("end: %s\n", $end->value);

if (is_file($folder.'/out')) {
    printf('program said: %s', file_get_contents($folder.'/out'));
}

$child = (int) @file_get_contents($childFile);

if ($child > 0) {
    $left = $isLive($child);
    printf("descendant: %s when run() returned\n", $left ? 'still running' : 'gone');

    if ($left) {
        posix_kill($child, SIGKILL);
    }
}
