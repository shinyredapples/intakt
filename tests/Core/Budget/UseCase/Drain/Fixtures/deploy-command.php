<?php

declare(strict_types=1);

use Intakt\Tests\Core\Budget\UseCase\Drain\Fixtures\ProcessStatLine;

// Loaded by its path, because this command runs without the autoloader, as a deploy command of another program would.
require_once __DIR__.'/ProcessStatLine.php';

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

// Runs until the test writes the given file. It ends too once the test removed its folder, or after a minute, so a deploy the test killed leaves no command behind.
if ('run-until-told' === $mode) {
    echo "the command runs\n";
    $word = $arguments[2];
    $until = hrtime(true) + 60 * 1_000_000_000;

    while (!is_file($word)) {
        if (!is_dir(dirname($word)) || hrtime(true) >= $until) {
            exit(3);
        }

        usleep(10_000);
        clearstatcache();
    }

    echo "the command ends\n";

    exit(0);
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

// A zombie in the leader's group whose parent stays outside the group and never reaps it: the leader leaves only once it has seen the state Z, because the test must not race the member's exit. The parent runs without the marker, because the cleanup would stop it as a detached descendant and the zombie would be reaped.
if ('leave-a-zombie' === $mode) {
    $holder = proc_open(
        [PHP_BINARY, __FILE__, 'hold-a-zombie'],
        [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes,
        env_vars: array_diff_key(getenv(), ['INTAKT_DEPLOY_MARKER' => true]),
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

// A child that leaves the group with setpgid() but stays in the session, or leaves the session with setsid(), and survives SIGTERM: it records the signal in the given file and keeps running. It reports its pid, group and session only once both are set, before the leader exits.
if ('leave-the-group' === $mode || 'leave-the-session' === $mode) {
    $leave = 'leave-the-group' === $mode ? 'posix_setpgid(0, 0);' : 'posix_setsid();';
    $child = proc_open(
        [PHP_BINARY, '-r', $leave.' pcntl_async_signals(true); pcntl_signal(SIGTERM, static function () use ($argv): void { file_put_contents($argv[1], "SIGTERM\n", FILE_APPEND); }); echo getmypid(), " group ", posix_getpgid(0), " session ", posix_getsid(0), "\n"; while (true) { sleep(1); }', '--', $arguments[2]],
        [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes,
    );
    assert(false !== $child);
    echo 'child ', trim((string) fgets($pipes[1])), "\n";

    exit(0);
}

// The command exits only after the race's leader has reported, because the leader's session and ignored SIGTERM must be set before the cleanup begins.
if ('leave-a-racing-leader' === $mode) {
    $leader = proc_open(
        [PHP_BINARY, __FILE__, 'lead-a-race', $arguments[2]],
        [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes,
    );
    assert(false !== $leader);
    fgets($pipes[1]);

    exit(0);
}

// A marked process that leads a session of its own and, once RacingLeaderProcessTable has captured the listing it is in, forks a child and exits before its status is read. It ignores SIGTERM, because the cleanup may find it before that listing, and the child does not, so it ends without a grace. Its waits end after a while, because no SIGTERM stops it if the test fails before the race.
if ('lead-a-race' === $mode) {
    if (-1 === posix_setsid()) {
        exit(3);
    }

    pcntl_signal(SIGTERM, SIG_IGN);
    $race = $arguments[2];
    $waitFor = static function (string $file): void {
        $until = hrtime(true) + 30 * 1_000_000_000;

        while (!is_file($file)) {
            if (hrtime(true) >= $until) {
                exit(3);
            }

            usleep(1000);
            clearstatcache();
        }
    };

    file_put_contents($race.'/leader', (string) getmypid());
    echo "ready\n";
    $waitFor($race.'/fork');

    $forked = pcntl_fork();
    if (-1 === $forked) {
        exit(3);
    }

    if (0 === $forked) {
        pcntl_signal(SIGTERM, SIG_DFL);
        // Renamed into place, because the test must not read a pid that is half written.
        file_put_contents($race.'/child.part', (string) getmypid());
        rename($race.'/child.part', $race.'/child');
        sleep(60);

        exit(0);
    }

    $waitFor($race.'/child');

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
    // The fixed pids of every table, except the session leader 4194305, start at 4194310, because Linux gives none above 4194304: this command can never run under one of them, nor can the ids derived from its pid reach them.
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
        touch($arguments[2].'/4194312');

        exit(0);
    }

    $statLine = static fn (int $pid, string $state, int ...$groupSessionThreadsStart): string => new ProcessStatLine($pid, 'a b', $state, ...$groupSessionThreadsStart)->line();
    $format = static fn (int $pid, string $state, int $threads = 1): string => $statLine($pid, $state, (int) getmypid(), (int) getmypid(), $threads, 100);
    // Both ids are derived from the leader's pid, because a fixed one can be the pid this command happens to run under, which would put an outsider in the group or a process of another session in the deploy's.
    $groupOutside = (int) getmypid() + 1;
    $anotherSession = (int) getmypid() + 2;
    // In another group and the leader's session, because that is what a process that left the group with setpgid() shows.
    $outsider = static fn (int $pid, string $state = 'S', int $threads = 1): string => $statLine($pid, $state, $groupOutside, (int) getmypid(), $threads, 100);
    $marked = 'INTAKT_DEPLOY_MARKER='.getenv('INTAKT_DEPLOY_MARKER');
    // An entry without a folder stands for a process that is listed and gone at its read, because a real one cannot be timed to end there. Without an environment of its own a process gets one that lacks the marker, because an unreadable one would keep the cleanup going; null leaves it unreadable.
    $write = static function (string $folder, ?string $line, ?string $environment = "PATH=/bin\0"): void {
        if (null === $line) {
            mkdir(dirname($folder), 0777, true);
            touch($folder);

            return;
        }

        // The entry can be there already, because a test may put a process in the table before the launch.
        if (!is_dir($folder)) {
            mkdir($folder, 0777, true);
        }

        file_put_contents($folder.'/stat', $line);
        if (null !== $environment) {
            file_put_contents($folder.'/environ', $environment);
        }
    };

    // In a session of its own that neither it nor the deploy leads, because then only its marker links it to the deploy.
    $elsewhere = static fn (int $pid, string $state = 'S', int $start = 300): string => $statLine($pid, $state, $anotherSession, $anotherSession, 1, $start);
    // Each time 4240, a zombie of the session, is checked, one scan's listing is over: the third is the confirming scan's. So a process that comes with the second is first listed by that scan, and the child that comes with the third is missed by it.
    $inTheConfirmingListing = '/.on-4240-0/.on-4240-0/4242';
    $afterTheConfirmingListing = '/.on-4240-0/.on-4240-0/.on-4240-0/4243';
    $lateChild = ['/4240' => [$outsider(4240, 'Z')], $afterTheConfirmingListing => [$elsewhere(4243), $marked."\0"]];
    // Session 4194305 is the one deploy-owner.php puts 4242 in before the launch, with start time 300 when the test says so, and 4243 comes into it, or into one of its own, after the launch.
    $older = static fn (int $pid, int $start, string $state = 'S'): string => $statLine($pid, $state, 4194305, 4194305, 1, $start);
    $member = ['/4242' => [$older(4242, 300)]];
    // A later process with the deploy's group id, in a session that has the same id or in another one. It comes with the group's SIGKILL, which finds no process, or a second later with the SIGKILL that ends the last process the cleanup knew, because only then is the id surely reused after the group was found empty.
    $ofTheReusedGroup = static fn (int $session, int $pid = 4242): string => $statLine($pid, 'S', (int) getmypid(), $session, 1, 300);
    // The child of a marked process takes the freed id as its pid, because only a process with that pid can start a session or a group of that id, and it leads one in its parent's session or in its own.
    $markedChild = static fn (int $session): array => ['/4240' => [$elsewhere(4240), $marked."\0"], '/.on-4240-9/'.getmypid() => [$ofTheReusedGroup($session, (int) getmypid()), $marked."\0"]];
    $detached = match ($arguments[3]) {
        'group-id-reused-at-the-group-kill' => ['/.on-group-9/4242' => [$ofTheReusedGroup((int) getmypid())]],
        'group-id-reused-elsewhere-at-the-group-kill' => ['/.on-group-9/4242' => [$ofTheReusedGroup($anotherSession)]],
        'group-id-reused-in-a-later-round' => ['/4240' => [$outsider(4240)], '/.on-4240-9/4242' => [$ofTheReusedGroup((int) getmypid())]],
        'group-id-reused-elsewhere-in-a-later-round' => ['/4240' => [$outsider(4240)], '/.on-4240-9/4242' => [$ofTheReusedGroup($anotherSession)]],
        'group-id-reused-by-a-marked-child' => $markedChild((int) getmypid()),
        'group-id-reused-elsewhere-by-a-marked-child' => $markedChild($anotherSession),
        'unreadable-in-an-older-session' => [...$member, '/4243' => [$older(4243, 400), null]],
        'empty-in-an-older-session' => [...$member, '/4243' => [$older(4243, 400), '']],
        'unreadable-in-an-older-session-of-a-zombie' => ['/4242' => [$older(4242, 300, 'Z'), ''], '/4243' => [$older(4243, 400), null]],
        'unreadable-in-a-session-its-older-member-left' => ['/4242' => [$statLine(4242, 'S', 4242, 4242, 1, 300)], '/4243' => [$older(4243, 400), null]],
        'unreadable-in-a-new-session' => [...$member, '/4243' => [$statLine(4243, 'S', 4243, 4243, 1, 400), null]],
        'marked-in-an-older-session' => [...$member, '/4243' => [$older(4243, 400), $marked."\0"]],
        'detached' => ['/4242' => [$elsewhere(4242), "A=1\0".$marked."\0B=2\0"]],
        // Leaves the unreadable 4242 as deploy-owner.php made it before the launch, because only the listing taken then shows that one to be a stranger.
        'detached-beside-an-unreadable-older-one' => ['/4243' => [$elsewhere(4243), $marked."\0"]],
        'detached-of-another-run' => ['/4242' => [$elsewhere(4242), 'INTAKT_DEPLOY_MARKER='.str_repeat('0', 32)."\0"]],
        'detached-with-a-longer-value' => ['/4242' => [$elsewhere(4242), $marked."0\0"]],
        'detached-with-a-longer-name' => ['/4242' => [$elsewhere(4242), 'OLD_'.$marked."\0"]],
        'detached-without-a-readable-environment' => ['/4242' => [$elsewhere(4242), null]],
        'detached-with-an-empty-environment' => ['/4242' => [$elsewhere(4242), '']],
        'detached-without-a-readable-status' => ['/4242' => ["4242 (a b\n", $marked."\0"]],
        'detached-without-a-start-time' => ['/4242' => [new ProcessStatLine(4242, 'a b', 'S', $anotherSession, $anotherSession, 1, 300)->lineWithoutAStartTime(), $marked."\0"]],
        'detached-of-the-kernel' => ['/4242' => [$statLine(4242, 'S', 0, 0, 1, 300), null]],
        // Written over the entry deploy-owner.php made before the launch, because only its start time there, this one or another, may decide.
        'unreadable-since-before-the-launch' => ['/4242' => [$statLine(4242, 'S', 4194305, 4194305, 1, 300), null]],
        'detached-zombie' => ['/4242' => [$elsewhere(4242, 'Z'), '']],
        'detached-at-the-group-kill' => ['/.on-group-9/4242' => [$elsewhere(4242), $marked."\0"]],
        'detached-replaced-at-the-sigterm' => ['/4241' => [$elsewhere(4241), $marked."\0"], '/4242' => [$elsewhere(4242), $marked."\0"], '/.on-4241-15/4242' => [$elsewhere(4242, start: 400)]],
        'detached-replaced-at-the-sigkill' => ['/4241' => [$elsewhere(4241), $marked."\0"], '/4242' => [$elsewhere(4242), $marked."\0"], '/.on-4241-9/4242' => [$elsewhere(4242, start: 400)]],
        'detached-while-the-group-id-is-taken' => ['/4242' => [$elsewhere(4242), $marked."\0"], '/4243' => [$statLine(4243, 'S', (int) getmypid(), $anotherSession, 1, 300)]],
        'late-child-of-a-vanished' => [...$lateChild, $inTheConfirmingListing => [null]],
        'late-child-of-a-zombie' => [...$lateChild, $inTheConfirmingListing => [$elsewhere(4242, 'Z'), '']],
        'late-child-of-one-that-dropped-the-marker' => [...$lateChild, $inTheConfirmingListing => [$elsewhere(4242)]],
        'unrelated-gone-in-the-confirming-listing' => ['/4240' => [$outsider(4240, 'Z')], $inTheConfirmingListing => [null]],
        'unreadable-late-child-of-a-vanished' => ['/4240' => [$outsider(4240, 'Z')], $inTheConfirmingListing => [null], $afterTheConfirmingListing => [$elsewhere(4243), null]],
        default => null,
    };

    if (null !== $detached) {
        foreach ($detached as $path => $entry) {
            $write($arguments[2].$path, ...$entry);
        }

        exit(0);
    }

    // A change under .on-<target>-<signal> is moved into the table by deploy-owner.php when that signal goes to that target, because only then is the point of the cleanup at which a pid is taken by a process of another session, or a process appears, forced; the listing skips the dot folder.
    $outsiders = match ($arguments[3]) {
        'outsider', 'outsider-at-the-group-kill' => [4194312 => $outsider(4194312)],
        'outsider-without-a-start-time' => [4194312 => new ProcessStatLine(4194312, 'a b', 'S', $groupOutside, (int) getmypid(), 1, 100)->lineWithoutAStartTime()],
        'outsider-zombie' => [4194312 => $outsider(4194312, 'Z')],
        'outsider-zombie-with-two-threads' => [4194312 => $outsider(4194312, 'Z', 2)],
        'outsider-dead-with-two-threads' => [4194312 => $outsider(4194312, 'X', 2)],
        'outsiders-replaced-at-the-sigterm', 'outsiders-replaced-at-the-sigkill', 'outsiders-replaced-with-the-same-start-at-the-sigterm', 'outsiders-replaced-with-the-same-start-at-the-sigkill', 'outsiders-unreadable-at-the-sigterm' => [4194311 => $outsider(4194311), 4194312 => $outsider(4194312)],
        default => null,
    };

    $begin = $outsider(4194310, 'Z');
    $chain = match ($arguments[3]) {
        // Each parent forks after a scan's listing and ends or leaves the session before its read: 4194310 in the scan the cleanup begins with, 4194311 in the first round's, and its child, which brings 4194313, in the confirming one. A signal-zero kill of that scan brings the child, because the listing is over by then.
        'chain-vanished' => ['/4194310' => $begin, '/.on-4194310-0/4194311' => null, '/.on-4194310-0/.on-4194311-0/4194312' => null, '/.on-4194310-0/.on-4194311-0/.on-4194312-0/4194313' => $outsider(4194313)],
        'chain-zombie' => ['/4194310' => $begin, '/.on-4194310-0/4194311' => $outsider(4194311, 'Z'), '/.on-4194310-0/.on-4194311-0/4194312' => $outsider(4194312, 'Z'), '/.on-4194310-0/.on-4194311-0/.on-4194312-0/4194313' => $outsider(4194313)],
        'chain-zombie-in-the-group' => ['/4194310' => $begin, '/.on-4194310-0/4194311' => $outsider(4194311, 'Z'), '/.on-4194310-0/.on-4194311-0/4194312' => $format(4194312, 'Z'), '/.on-4194310-0/.on-4194311-0/.on-4194312-0/4194313' => $outsider(4194313)],
        // The check of the zombie 4194311 brings the child in the confirming scan, because the read of 4194312 sends no signal.
        'chain-being-reaped' => ['/4194310' => $begin, '/.on-4194310-0/4194311' => $outsider(4194311, 'Z'), '/.on-4194310-0/.on-4194311-0/4194312' => $statLine(4194312, 'X', -1, -1, 0, 100), '/.on-4194310-0/.on-4194311-0/.on-4194311-0/4194313' => $outsider(4194313), '/.on-4194313-15/4194312' => null],
        // One past the highest pid Linux gives, because the leader of its own session would lead the deploy's if this command ran under that pid.
        'chain-left-with-setsid' => ['/4194310' => $begin, '/.on-4194310-0/4194311' => $outsider(4194311, 'Z'), '/.on-4194310-0/.on-4194311-0/4194305' => $statLine(4194305, 'S', 4194305, 4194305, 1, 100), '/.on-4194310-0/.on-4194311-0/.on-4194311-0/4194313' => $outsider(4194313)],
        // No chain, because a process the earlier scans read in another session is only gone at the confirming scan's read.
        'another-session-vanished' => ['/4194312' => $statLine(4194312, 'S', $anotherSession, $anotherSession, 1, 100), '/.on-group-9/4194312' => null],
        // The SIGKILL to 4194312 ends the deploy's session and the round, so the next round is the first to read what comes with it: a new session with the same id, because its leader took the freed pid, or a process that leads a session of its own.
        'session-id-taken' => ['/4194312' => $outsider(4194312), '/.on-4194312-9/'.getmypid() => $statLine((int) getmypid(), 'S', (int) getmypid(), (int) getmypid(), 1, 300), '/.on-4194312-9/4194313' => $statLine(4194313, 'S', $groupOutside, (int) getmypid(), 1, 301)],
        'session-id-taken-and-its-leader-gone' => ['/4194312' => $outsider(4194312), '/.on-4194312-9/4194313' => $statLine(4194313, 'S', $groupOutside, (int) getmypid(), 1, 301)],
        'session-id-taken-and-its-process-vanished' => ['/4194312' => $outsider(4194312), '/.on-4194312-9/4194314' => null, '/.on-4194312-9/.on-4194314-0/4194313' => $statLine(4194313, 'S', $groupOutside, (int) getmypid(), 1, 301)],
        'a-new-leader-elsewhere' => ['/4194312' => $outsider(4194312), '/.on-4194312-9/4194305' => $statLine(4194305, 'S', 4194305, 4194305, 1, 300)],
        // The same two, but the pid was one of another session in the round before, because a pid freed between two rounds can go to a process of the new session.
        'session-id-taken-and-its-process-vanished-with-a-known-pid' => ['/4194312' => $outsider(4194312), '/4194314' => $statLine(4194314, 'S', $anotherSession, $anotherSession, 1, 100), '/.on-4194312-9/4194314' => null, '/.on-4194312-9/.on-4194314-0/4194313' => $statLine(4194313, 'S', $groupOutside, (int) getmypid(), 1, 301)],
        'a-new-leader-elsewhere-with-a-known-pid' => ['/4194312' => $outsider(4194312), '/4194305' => $statLine(4194305, 'S', 4194305, 4194305, 1, 100), '/.on-4194312-9/4194305' => $statLine(4194305, 'S', 4194305, 4194305, 1, 300)],
        // The group's only member ends with SIGTERM, and a job of another session gets the group's id, because a shell makes each job's first process lead a group.
        'group-id-taken' => ['/4194312' => $format(4194312, 'S'), '/.on-group-15/4194312' => $statLine(4194312, 'S', (int) getmypid(), $anotherSession, 1, 300)],
        // The member's pid goes to an unrelated process, and 4194314, before in another session, to one of the new session that is read while it is reaped, because only its pid then links the two rounds.
        'group-id-taken-and-its-process-reaped-with-a-known-pid' => ['/4194312' => $format(4194312, 'S'), '/4194314' => $statLine(4194314, 'S', $anotherSession, $anotherSession, 1, 100), '/.on-group-15/4194312' => $statLine(4194312, 'S', $anotherSession, $anotherSession, 1, 300), '/.on-group-15/4194314' => $statLine(4194314, 'X', -1, -1, 0, 300)],
        default => null,
    };

    if (null !== $chain) {
        foreach ($chain as $path => $line) {
            $write($arguments[2].$path, $line);
        }

        exit(0);
    }

    if (null !== $outsiders) {
        mkdir($arguments[2], 0777, true);
        $folder = 'outsider-at-the-group-kill' === $arguments[3] ? $arguments[2].'/.on-group-9' : $arguments[2];
        foreach ($outsiders as $pid => $line) {
            $write($folder.'/'.$pid, $line);
        }

        // A process of another session takes pid 4194312, because a pid freed after the scan can go to any process: with another start time, or with the same one, because a start time counts clock ticks and a process can also leave the session with setsid() and keep it.
        $ofAnotherSession = static fn (int $start): string => $statLine(4194312, 'S', $anotherSession, $anotherSession, 1, $start);
        // Or the status line of 4194312 cannot be read at the SIGTERM to 4194311, right before its own SIGTERM, and can again from the SIGKILL to 4194311 on.
        $changes = match ($arguments[3]) {
            'outsiders-replaced-at-the-sigterm' => ['/.on-4194311-15/4194312' => $ofAnotherSession(200)],
            'outsiders-replaced-at-the-sigkill' => ['/.on-4194311-9/4194312' => $ofAnotherSession(200)],
            'outsiders-replaced-with-the-same-start-at-the-sigterm' => ['/.on-4194311-15/4194312' => $ofAnotherSession(100)],
            'outsiders-replaced-with-the-same-start-at-the-sigkill' => ['/.on-4194311-9/4194312' => $ofAnotherSession(100)],
            'outsiders-unreadable-at-the-sigterm' => ['/.on-4194311-15/4194312' => "4194312 (a b\n", '/.on-4194311-9/4194312' => $outsider(4194312)],
            default => [],
        };
        foreach ($changes as $path => $line) {
            $write($arguments[2].$path, $line);
        }

        exit(0);
    }

    mkdir($arguments[2].'/4194312', 0777, true);

    if ('unreadable' === $arguments[3]) {
        mkdir($arguments[2].'/4194312/stat');
    } else {
        [$state, $threads] = match ($arguments[3]) {
            'zombie', 'zombie-and-live' => ['Z', 1],
            'zombie-with-two-threads' => ['Z', 2],
            'dead-with-two-threads' => ['X', 2],
            default => ['S', 1],
        };
        file_put_contents($arguments[2].'/4194312/stat', $format(4194312, $state, $threads));
    }

    if ('zombie-and-live' === $arguments[3]) {
        mkdir($arguments[2].'/4194313', 0777, true);
        file_put_contents($arguments[2].'/4194313/stat', $format(4194313, 'S'));
    }

    exit(0);
}

exit(2);
