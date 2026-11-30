<?php

declare(strict_types=1);

// Run from the repository root: php upstream/process-iterator-unbounded-pieces/reproduce.php

use Symfony\Component\Process\Process;

require dirname(__DIR__, 2).'/vendor/autoload.php';

const PRINTED = 268_435_456;
const MOST = 1_048_576;

ini_set('memory_limit', '-1');

$process = new Process(['dd', 'if=/dev/zero', 'bs=4096', 'count='.intdiv(PRINTED, 4096)]);
$process->start();
$before = memory_get_peak_usage();
$read = 0;
$longest = 0;

foreach ($process->getIterator(Process::ITER_SKIP_ERR) as $piece) {
    $read += strlen($piece);
    $longest = max($longest, strlen($piece));
}

printf("%.1f MiB read, the longest piece %.1f MiB, peak memory grew by %.1f MiB\n", $read / MOST, $longest / MOST, (memory_get_peak_usage() - $before) / MOST);

if (PRINTED !== $read || $longest > MOST) {
    exit(1);
}

echo 'REPRODUCTION PASSES', PHP_EOL;
