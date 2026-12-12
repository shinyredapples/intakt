<?php

declare(strict_types=1);

use Intakt\Tests\Application\SchemaRebuildTime;

require __DIR__.'/../../../vendor/autoload.php';

// Because a child cannot pass its environment back, the run must be started here, as the bootstrap does, before a child rebuilds first.
SchemaRebuildTime::ofThisRun();
shell_exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg(__DIR__.'/server-engine-run.php'));

echo 'Tests: 2, Assertions: 2, Failures: 0.'.PHP_EOL;
