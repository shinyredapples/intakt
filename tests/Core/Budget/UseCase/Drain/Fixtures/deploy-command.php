<?php

declare(strict_types=1);

// A local stand-in for a deploy command, so DeployProcessesOnTheInstallTest sees from inside the deploy what the supervisor gave it: each mode reports before it exits, so the test reads what it saw instead of racing it.
$mode = $argv[1] ?? '';

if ('report' === $mode) {
    echo 'report ', getmypid(), ' ', posix_getsid(0), ' ', posix_getpgid(0), ' ', getenv('INTAKT_DEPLOY_MARKER'), ' ', getenv('APP_ENV'), "\n";

    exit(0);
}

if ('signal' === $mode) {
    posix_kill((int) getmypid(), 9);
    sleep(60);
}

if ('fail' === $mode) {
    exit((int) ($argv[2] ?? 1));
}

if ('leave-a-child' === $mode) {
    $child = proc_open(
        [PHP_BINARY, '-r', 'echo getmypid(), "\n"; sleep(600);'],
        [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes,
    );
    assert(false !== $child);
    // Read before the leader exits, so the child is surely in the group when the test looks.
    echo 'child ', trim((string) fgets($pipes[1])), "\n";

    exit(0);
}

exit(2);
