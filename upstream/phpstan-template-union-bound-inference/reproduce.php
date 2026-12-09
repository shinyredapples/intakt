<?php

declare(strict_types=1);

// Run from the repository root: php upstream/phpstan-template-union-bound-inference/reproduce.php

use Symfony\Component\Process\Process;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$fixture = __DIR__.'/Check.php';

$phpstan = new Process([PHP_BINARY, dirname(__DIR__, 2).'/vendor/bin/phpstan', 'analyse', '--level=max', '--no-progress', '--error-format=raw', $fixture], __DIR__);
$phpstan->run();
echo trim($phpstan->getOutput().$phpstan->getErrorOutput()), PHP_EOL;

if (!$phpstan->isSuccessful()) {
    exit(1);
}

echo 'REPRODUCTION PASSES', PHP_EOL;
