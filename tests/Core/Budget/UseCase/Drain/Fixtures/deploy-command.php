<?php

declare(strict_types=1);

// A local stand-in for a deploy command, so DeployProcessesOnTheInstallTest sees from inside the deploy what the supervisor gave it: "report" prints its pid, session, group, deploy marker and APP_ENV; "fail <code>" exits with that code; "leave-a-child" starts a child in the leader's group, waits until that child reports, prints "child <pid>" and exits at once, while the child sleeps until the test kills it.
$mode = $argv[1] ?? '';

if ('report' === $mode) {
    echo 'report ', getmypid(), ' ', posix_getsid(0), ' ', posix_getpgid(0), ' ', getenv('INTAKT_DEPLOY_MARKER'), ' ', getenv('APP_ENV'), "\n";

    exit(0);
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
