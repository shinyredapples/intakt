<?php

declare(strict_types=1);

use Intakt\Core\Review\Infrastructure\CloneAccess;

// A catch-up's worker for CloneAccessTest: it holds the access to the clone named first until it is killed, beside a reviewer CLI of its own that outlives it. It reports only after the child's exec, so a lock the child could inherit would already be held.
require dirname(__DIR__, 5).'/vendor/autoload.php';

$arguments = $_SERVER['argv'] ?? [];
assert(is_array($arguments) && is_string($arguments[1] ?? null));

new CloneAccess()->whileGranted($arguments[1], static function (): void {
    $child = proc_open(
        [PHP_BINARY, '-r', 'echo getmypid(), "\n"; sleep(600);'],
        [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes,
    );
    assert(false !== $child);
    echo 'child ', trim((string) fgets($pipes[1])), "\n";
    sleep(600);
});
