<?php

declare(strict_types=1);

// A local stand-in for a deploy command, so DeployProcessesOnTheInstallTest sees from inside the deploy what the supervisor gave it: each mode reports before it exits, so the test reads what it saw instead of racing it.
/** @var list<string> $arguments */
$arguments = $_SERVER['argv'];
$mode = $arguments[1] ?? '';

if ('report' === $mode) {
    echo 'report ', getmypid(), ' ', posix_getsid(0), ' ', posix_getpgid(0), ' ', getenv('INTAKT_DEPLOY_MARKER'), ' ', getenv('APP_ENV'), "\n";

    exit(0);
}

if ('signal' === $mode) {
    posix_kill((int) getmypid(), 9);
    sleep(60);
}

if ('fail' === $mode) {
    exit((int) ($arguments[2] ?? 1));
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

    if ('fail' === ($arguments[2] ?? '')) {
        exit(3);
    }

    if ('signal' === ($arguments[2] ?? '')) {
        posix_kill((int) getmypid(), 9);
        sleep(60);
    }

    exit(0);
}

// A zombie in the leader's group whose parent leaves the session and never reaps it: the leader leaves only once it has seen the state Z, because the test must not race the member's exit. The holder starts with an empty environment, so it carries no marker and is the documented limit the cleanup cannot find.
if ('leave-a-zombie' === $mode) {
    $holder = proc_open(
        [PHP_BINARY, __FILE__, 'hold-a-zombie'],
        [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes,
        null,
        [],
    );
    assert(false !== $holder);
    [$holderPid, $zombie] = explode(' ', trim((string) fgets($pipes[1])));

    do {
        $stat = (string) file_get_contents('/proc/'.$zombie.'/stat');
    } while (!str_contains($stat, ') Z '));

    echo 'holder ', $holderPid, ' zombie ', $zombie, "\n";

    exit(0);
}

// The member is forked while this process is still in the leader's group, so it stays there; this process then starts a session of its own, so it is outside the group it holds the zombie of.
if ('hold-a-zombie' === $mode) {
    $member = proc_open(
        [PHP_BINARY, '-r', 'echo getmypid(), "\n";'],
        [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes,
    );
    assert(false !== $member);
    // The member reports its own pid, so this process never calls proc_get_status() and never reaps it.
    $zombie = trim((string) fgets($pipes[1]));
    posix_setsid();
    echo getmypid(), ' ', $zombie, "\n";
    sleep(600);
}

// A child in a session of its own that keeps the marker, so only the marker scan finds it; one ignoring SIGTERM ends only by the SIGKILL after the grace, so an early end leaves it running.
if (in_array($mode, ['leave-a-detached-child', 'leave-a-detached-child-ignoring-sigterm'], true)) {
    $ignore = 'leave-a-detached-child-ignoring-sigterm' === $mode ? 'pcntl_signal(SIGTERM, SIG_IGN); ' : '';
    $child = proc_open(
        [PHP_BINARY, '-r', $ignore.'posix_setsid(); echo getmypid(), " ", posix_getsid(0), "\n"; sleep(600);'],
        [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes,
    );
    assert(false !== $child);
    [$pid, $session] = explode(' ', trim((string) fgets($pipes[1])));
    echo 'child ', $pid, "\n", 'session ', $session, "\n";

    exit(0);
}

// A child with an empty environment that moves to a group of its own within the leader's session, so only the session finds it.
if ('leave-a-regrouped-child' === $mode) {
    $child = proc_open(
        [PHP_BINARY, '-r', 'posix_setpgid(0, 0); echo getmypid(), " ", posix_getpgid(0), " ", count(getenv()), "\n"; sleep(600);'],
        [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes,
        null,
        [],
    );
    assert(false !== $child);
    [$pid, $group, $variables] = explode(' ', trim((string) fgets($pipes[1])));
    echo 'child ', $pid, "\n", 'regrouped ', $group, ' with ', $variables, " variables\n";

    exit(0);
}

// A child in a session of its own whose environment holds the marker only inside another variable and after a longer value, so an exact match on whole entries does not take it for the deploy's.
if ('leave-a-child-with-another-marker' === $mode) {
    $marker = (string) getenv('INTAKT_DEPLOY_MARKER');
    $child = proc_open(
        [PHP_BINARY, '-r', 'posix_setsid(); echo getmypid(), "\n"; sleep(600);'],
        [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes,
        null,
        ['NOTE' => 'INTAKT_DEPLOY_MARKER='.$marker, 'INTAKT_DEPLOY_MARKER' => $marker.'0'],
    );
    assert(false !== $child);
    echo 'child ', trim((string) fgets($pipes[1])), "\n";

    exit(0);
}

// A child that survives SIGTERM: it records the signal in the given file and keeps running, so only SIGKILL after it ends the child. It reports its pid only once the handler is installed.
if ('leave-a-child-that-survives-sigterm' === $mode) {
    $child = proc_open(
        [PHP_BINARY, '-r', 'pcntl_async_signals(true); pcntl_signal(SIGTERM, static function () use ($argv): void { file_put_contents($argv[1], "SIGTERM\n", FILE_APPEND); }); echo getmypid(), "\n"; while (true) { sleep(1); }', '--', $arguments[2]],
        [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes,
    );
    assert(false !== $child);
    echo 'child ', trim((string) fgets($pipes[1])), "\n";

    exit(0);
}

// A live child in the group and an empty process table for the cleanup, as a listing taken before a member forked it: the scan never sees the child, so only a signal to the whole group can stop it.
if ('hide-a-live-child' === $mode) {
    mkdir($arguments[2], 0777, true);
    $child = proc_open(
        [PHP_BINARY, '-r', 'echo getmypid(), "\n"; sleep(600);'],
        [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes,
    );
    assert(false !== $child);
    echo 'child ', trim((string) fgets($pipes[1])), "\n";

    exit(0);
}

// A process table of its own for the cleanup, with members the command writes before it exits: none, what a live process looks like, one whose status line cannot be read, one listed without a folder, a zombie alone, and a zombie next to a live process. Processes outside the group (group and session 4000) start at clock tick 500: one whose environment cannot be read, of this user or another. The test may run this mode before the launch too, so the listing made then holds the entries: newer-listed writes one that started at tick 600. For an unlistable table it writes nothing, so the folder does not exist.
if ('fake-members' === $mode) {
    [, , $table, $members] = $arguments;
    if ('unlistable' === $members) {
        exit(0);
    }

    if (!is_dir($table)) {
        mkdir($table, 0777, true);
    }

    // A listed entry that is no folder stands for a live process whose metadata cannot be read.
    if ('listed-without-folder' === $members) {
        touch($table.'/4242');

        exit(0);
    }

    $startedAt = 'newer-listed' === $members ? 600 : 500;
    $stat = static fn (int $pid, string $state, int $group): string => sprintf("%d (a b) %s 1 %d %d%s 1 0 %d 0\n", $pid, $state, $group, $group, str_repeat(' 0', 13), $startedAt);
    $uids = static fn (int $uid): string => sprintf("Name:\ta b\nUid:\t%d\t%d\t%d\t%d\n", $uid, $uid, $uid, $uid);
    $group = (int) getmypid();

    $processes = match ($members) {
        'none' => [],
        'unreadable' => [4242 => ['stat' => null]],
        'live', 'zombie' => [4242 => ['stat' => $stat(4242, 'live' === $members ? 'S' : 'Z', $group)]],
        'zombie-and-live' => [4242 => ['stat' => $stat(4242, 'Z', $group)], 4243 => ['stat' => $stat(4243, 'S', $group)]],
        'unreadable-environment' => [4245 => ['stat' => $stat(4245, 'S', 4000), 'environ' => null, 'status' => $uids(posix_getuid())]],
        'unreadable-environment-of-another-user' => [4245 => ['stat' => $stat(4245, 'S', 4000), 'environ' => null, 'status' => $uids(posix_getuid() + 1)]],
        'newer-listed' => [4246 => ['stat' => $stat(4246, 'S', 4000), 'environ' => '']],
        default => exit(2),
    };

    foreach ($processes as $pid => $files) {
        if (!is_dir($table.'/'.$pid)) {
            mkdir($table.'/'.$pid);
        }
        foreach ($files as $name => $content) {
            // A folder stands for a file that cannot be read, because reading it fails.
            if (null !== $content) {
                file_put_contents($table.'/'.$pid.'/'.$name, $content);
            } elseif (!is_dir($table.'/'.$pid.'/'.$name)) {
                mkdir($table.'/'.$pid.'/'.$name);
            }
        }
    }

    exit(0);
}

exit(2);
