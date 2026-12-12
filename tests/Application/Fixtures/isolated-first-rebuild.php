<?php

declare(strict_types=1);

use Intakt\Tests\Application\SchemaRebuildTime;

require __DIR__.'/../../../vendor/autoload.php';

// Stands in for a run whose first rebuild happens in an isolated test: the bootstrap has started the run, then a child process rebuilds and the run's own process reports.
SchemaRebuildTime::ofThisRun();
shell_exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg(__DIR__.'/server-engine-run.php'));

echo 'Tests: 2, Assertions: 2, Failures: 0.'.PHP_EOL;
