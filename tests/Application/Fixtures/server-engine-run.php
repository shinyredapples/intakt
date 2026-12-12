<?php

declare(strict_types=1);

use Intakt\Tests\Application\SchemaRebuildTime;
use Symfony\Component\Clock\MockClock;

require __DIR__.'/../../../vendor/autoload.php';

// Stands in for one engine's PHPUnit run: two schema rebuilds of a quarter second each, then the summary and the exit status a run would end with.
$clock = new MockClock();
SchemaRebuildTime::ofThisRun()->measure(static fn () => $clock->sleep(0.25), $clock);
SchemaRebuildTime::ofThisRun()->measure(static fn () => $clock->sleep(0.25), $clock);

$status = (int) getenv('ENGINE_EXIT_STATUS');
echo 'Tests: 2, Assertions: 2, Failures: '.$status.'.'.PHP_EOL;

exit($status);
