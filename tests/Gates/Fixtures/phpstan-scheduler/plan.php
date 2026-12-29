<?php

declare(strict_types=1);

use PHPStan\Parallel\Scheduler;

// Because PHPStan's scheduler is internal to PHPStan, it is driven from this fixture, outside the analysed code: a PHPStan release that changes it fails PhpStanWorkersTest instead of a gate.
$root = dirname(__DIR__, 4);

require $root.'/vendor/autoload.php';

$configuration = require $root.'/config/gates/phpstan-workers.php';
$maximum = $configuration['parameters']['parallel']['maximumNumberOfProcesses'] ?? Scheduler::AUTO;
$files = array_map(static fn (int $number): string => 'src/File'.$number.'.php', range(1, (int) $argv[1]));

// Because 20 files a job and 2 jobs a worker are PHPStan's own defaults, which this repository leaves as they are.
echo new Scheduler(20, $maximum, 2)->scheduleWork((int) $argv[2], $files, static fn (): int => 1)->getNumberOfProcesses();
