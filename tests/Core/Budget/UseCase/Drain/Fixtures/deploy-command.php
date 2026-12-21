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

// A zombie in the leader's group whose parent stays outside the group and never reaps it: the leader leaves only once it has seen the state Z, because the test must not race the member's exit.
if ('leave-a-zombie' === $mode) {
    $holder = proc_open(
        [PHP_BINARY, __FILE__, 'hold-a-zombie', (string) getmypid()],
        [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes,
    );
    assert(false !== $holder);
    [$holderPid, $zombie] = explode(' ', trim((string) fgets($pipes[1])));

    do {
        $stat = (string) file_get_contents('/proc/'.$zombie.'/stat');
    } while (!str_contains($stat, ') Z '));

    echo 'holder ', $holderPid, ' zombie ', $zombie, "\n";

    exit(0);
}

// Starts the member in the leader's group, then a session of its own, so it is neither a member of the group it holds the zombie of nor a process of the deploy's session the cleanup stops.
if ('hold-a-zombie' === $mode) {
    $member = proc_open(
        [PHP_BINARY, '-r', 'echo getmypid(), "\n";'],
        [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes,
    );
    assert(false !== $member);
    // The member reports its own pid, so this process never calls proc_get_status() and never reaps it.
    $zombie = trim((string) fgets($pipes[1]));
    if (-1 === posix_setsid()) {
        exit(3);
    }

    echo getmypid(), ' ', $zombie, "\n";
    sleep(600);
}

// A child that leaves the group with setpgid() but stays in the session, and survives SIGTERM: it records the signal in the given file and keeps running. It reports its pid, group and session only once both are set, before the leader exits.
if ('leave-the-group' === $mode) {
    $child = proc_open(
        [PHP_BINARY, '-r', 'posix_setpgid(0, 0); pcntl_async_signals(true); pcntl_signal(SIGTERM, static function () use ($argv): void { file_put_contents($argv[1], "SIGTERM\n", FILE_APPEND); }); echo getmypid(), " group ", posix_getpgid(0), " session ", posix_getsid(0), "\n"; while (true) { sleep(1); }', '--', $arguments[2]],
        [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes,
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

// A process table of its own for the cleanup, with members the command writes before it exits: none, what a live process looks like, one whose status line cannot be read, one listed without a folder, a zombie alone, a zombie next to a live process, and a process in state Z or X whose main thread exited while a second thread still runs; or processes of the session outside the group. For an unlistable table it writes nothing, so the folder does not exist.
if ('fake-members' === $mode) {
    if ('unlistable' === $arguments[3]) {
        exit(0);
    }

    if ('none' === $arguments[3]) {
        mkdir($arguments[2], 0777, true);

        exit(0);
    }

    // A listed entry that is no folder stands for a live process whose metadata cannot be read.
    if ('listed-without-folder' === $arguments[3]) {
        mkdir($arguments[2], 0777, true);
        touch($arguments[2].'/4242');

        exit(0);
    }

    // Through the start time (field 22 of proc_pid_stat(5)), because the cleanup tells a process outside the group apart by it.
    // One formatter for every synthetic status line, because the scan reads state (3), group (5), session (6), threads (20) and start time (22) by position and the cases must not drift apart.
    /** @param array{state?: string, group?: int, session?: int, threads?: int, start?: int} $fields */
    $statLine = static function (int $pid, array $fields): string {
        $fields += ['state' => 'S', 'group' => (int) getmypid(), 'session' => (int) getmypid(), 'threads' => 1, 'start' => 100];

        return sprintf("%d (a b) %s 1 %d %d 0 -1 0 0 0 0 0 0 0 0 0 20 0 %d 0 %d\n", $pid, $fields['state'], $fields['group'], $fields['session'], $fields['threads'], $fields['start']);
    };
    $format = static fn (int $pid, string $state, int $threads = 1): string => $statLine($pid, ['state' => $state, 'threads' => $threads]);
    // In a group of its own and the leader's session, because that is what a process that left the group with setpgid() shows.
    $outsider = static fn (int $pid, string $state = 'S', int $threads = 1): string => $statLine($pid, ['state' => $state, 'group' => $pid, 'threads' => $threads]);
    $write = static function (string $folder, string $line): void {
        mkdir($folder, 0777, true);
        file_put_contents($folder.'/stat', $line);
    };

    // A change under .on-<target>-<signal> is moved into the table by deploy-owner.php when that signal goes to that target, because only then is the point of the cleanup at which a pid is taken by a process of another session, or a process appears, forced; the listing skips the dot folder.
    $outsiders = match ($arguments[3]) {
        'outsider', 'outsider-at-the-group-kill' => [4242 => $outsider(4242)],
        'outsider-without-a-start-time' => [4242 => substr($outsider(4242), 0, -strlen(" 0 100\n"))."\n"],
        'outsider-zombie' => [4242 => $outsider(4242, 'Z')],
        'outsider-zombie-with-two-threads' => [4242 => $outsider(4242, 'Z', 2)],
        'outsider-dead-with-two-threads' => [4242 => $outsider(4242, 'X', 2)],
        'outsiders-replaced-at-the-sigterm', 'outsiders-replaced-at-the-sigkill', 'outsiders-replaced-with-the-same-start-at-the-sigterm', 'outsiders-replaced-with-the-same-start-at-the-sigkill', 'outsiders-unreadable-at-the-sigterm' => [4241 => $outsider(4241), 4242 => $outsider(4242)],
        default => null,
    };

    if (null !== $outsiders) {
        mkdir($arguments[2], 0777, true);
        $folder = 'outsider-at-the-group-kill' === $arguments[3] ? $arguments[2].'/.on-group-9' : $arguments[2];
        foreach ($outsiders as $pid => $line) {
            $write($folder.'/'.$pid, $line);
        }

        // A process of another session takes pid 4242, because a pid freed after the scan can go to any process: with another start time, or with the same one, because a start time counts clock ticks and a process can also leave the session with setsid() and keep it.
        $ofAnotherSession = static fn (int $start): string => $statLine(4242, ['group' => 4242, 'session' => 4242, 'start' => $start]);
        // Or the status line of 4242 cannot be read at the SIGTERM to 4241, right before its own SIGTERM, and can again from the SIGKILL to 4241 on.
        $changes = match ($arguments[3]) {
            'outsiders-replaced-at-the-sigterm' => ['/.on-4241-15/4242' => $ofAnotherSession(200)],
            'outsiders-replaced-at-the-sigkill' => ['/.on-4241-9/4242' => $ofAnotherSession(200)],
            'outsiders-replaced-with-the-same-start-at-the-sigterm' => ['/.on-4241-15/4242' => $ofAnotherSession(100)],
            'outsiders-replaced-with-the-same-start-at-the-sigkill' => ['/.on-4241-9/4242' => $ofAnotherSession(100)],
            'outsiders-unreadable-at-the-sigterm' => ['/.on-4241-15/4242' => "4242 (a b\n", '/.on-4241-9/4242' => $outsider(4242)],
            default => [],
        };
        foreach ($changes as $path => $line) {
            $write($arguments[2].$path, $line);
        }

        exit(0);
    }

    mkdir($arguments[2].'/4242', 0777, true);

    if ('unreadable' === $arguments[3]) {
        mkdir($arguments[2].'/4242/stat');
    } else {
        [$state, $threads] = match ($arguments[3]) {
            'zombie', 'zombie-and-live' => ['Z', 1],
            'zombie-with-two-threads' => ['Z', 2],
            'dead-with-two-threads' => ['X', 2],
            default => ['S', 1],
        };
        file_put_contents($arguments[2].'/4242/stat', $format(4242, $state, $threads));
    }

    if ('zombie-and-live' === $arguments[3]) {
        mkdir($arguments[2].'/4243', 0777, true);
        file_put_contents($arguments[2].'/4243/stat', $format(4243, 'S'));
    }

    exit(0);
}

exit(2);
