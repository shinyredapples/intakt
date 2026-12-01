<?php

declare(strict_types=1);

use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

$scratch = sys_get_temp_dir().'/rector-parallel-argument-list-'.getmypid();
$folder = $scratch.'/src/'.str_repeat('a_folder_with_a_long_name/', 5);
$filesystem = new Filesystem();
$paths = [];

for ($index = 0; $index < 1_000; ++$index) {
    $paths[] = $folder.'Clean'.$index.'.php';
    $filesystem->dumpFile(array_last($paths), "<?php\n\nfinal class Clean{$index}\n{\n}\n");
}

$config = "<?php\n\nreturn Rector\\Config\\RectorConfig::configure()->withParallel()->withPreparedSets(deadCode: true)";
$filesystem->dumpFile($scratch.'/command-line.php', $config.";\n");
$filesystem->dumpFile($scratch.'/configuration.php', $config.'->withPaths('.var_export($paths, true).");\n");

$cases = [
    'Command-line paths' => ['command-line.php', $paths],
    'Configuration paths' => ['configuration.php', []],
];
$passes = true;

foreach ($cases as $name => [$file, $arguments]) {
    $rector = new Process([PHP_BINARY, dirname(__DIR__, 2).'/vendor/bin/rector', 'process', '--dry-run', '--no-progress-bar', '--clear-cache', '--config='.$scratch.'/'.$file, ...$arguments], $scratch);
    $rector->run();
    $passes = $passes && $rector->isSuccessful();

    echo $name, ': ', strlen(implode(' ', $paths)), ' bytes, exit code ', $rector->getExitCode(), PHP_EOL;
    echo trim($rector->getOutput().$rector->getErrorOutput()), PHP_EOL;
}

$filesystem->remove($scratch);

if (!$passes) {
    exit(1);
}

echo 'REPRODUCTION PASSES', PHP_EOL;
