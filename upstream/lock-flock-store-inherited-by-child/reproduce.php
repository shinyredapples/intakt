<?php

declare(strict_types=1);

// Run from the repository root: php upstream/lock-flock-store-inherited-by-child/reproduce.php
// Exits 1 while FlockStore's lock outlives its killed owner in the owner's child process.

use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;

require dirname(__DIR__, 2).'/vendor/autoload.php';

if ('owner' === ($argv[1] ?? null)) {
    $lock = new LockFactory(new FlockStore($argv[2]))->createLock('resource');
    $lock->acquire() || exit(3);
    $child = proc_open(['sleep', '30'], [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes);
    echo proc_get_status($child)['pid'], PHP_EOL;
    sleep(30);

    exit(0);
}

$directory = sys_get_temp_dir().'/flock-store-child-'.bin2hex(random_bytes(4));
mkdir($directory);
$owner = proc_open([PHP_BINARY, __FILE__, 'owner', $directory], [['file', '/dev/null', 'r'], ['pipe', 'w'], ['file', '/dev/null', 'w']], $pipes);
$child = (int) trim((string) fgets($pipes[1]));
proc_terminate($owner, SIGKILL);
proc_close($owner);

$lock = new LockFactory(new FlockStore($directory))->createLock('resource');
$acquired = $lock->acquire();
printf("owner killed, its child (pid %d) alive: %s, lock acquired after the owner died: %s\n", $child, posix_kill($child, 0) ? 'yes' : 'no', $acquired ? 'yes' : 'no');
posix_kill($child, SIGKILL);
$acquired && $lock->release();

exit($acquired ? 0 : 1);
