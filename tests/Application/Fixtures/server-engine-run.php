<?php

declare(strict_types=1);

use Intakt\Tests\Application\SchemaRebuildTime;

require __DIR__.'/../../../vendor/autoload.php';

// Stands in for one engine's PHPUnit run: two schema rebuilds of a quarter second each, then the summary and the exit status a run would end with.
$ticks = static fn (): Closure => static function (): int {
    static $n = 0;

    return 250_000_000 * $n++;
};
SchemaRebuildTime::ofThisRun()->measure(static fn () => null, $ticks());
SchemaRebuildTime::ofThisRun()->measure(static fn () => null, $ticks());

$status = (int) getenv('ENGINE_EXIT_STATUS');
echo 'Tests: 2, Assertions: 2, Failures: '.$status.'.'.PHP_EOL;

exit($status);
