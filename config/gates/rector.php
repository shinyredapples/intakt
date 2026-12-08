<?php

declare(strict_types=1);

use Intakt\Gates\GatesCache;
use Intakt\Gates\RectorPathBatches;
use Intakt\Gates\RectorPathsFile;
use Rector\Config\RectorConfig;
use Rector\Php55\Rector\String_\StringClassNameToClassConstantRector;

$pathsIn = static fn (string $file): array => array_map(static fn (string $path): string => getcwd().'/'.$path, RectorPathsFile::read($file));
$pathsFile = getenv(RectorPathsFile::VARIABLE);
// Because the gate names its files in a paths file, a run started by hand without one takes its paths from the command line instead
$paths = is_string($pathsFile) ? $pathsIn($pathsFile) : [];
$everyFile = getenv(RectorPathsFile::EVERY_FILE_VARIABLE);

return RectorConfig::configure()
    ->withPaths($paths)
    // Because a batch must resolve the classes of the other batches as a run over every file does, and Rector keeps these paths off the workers' command lines
    ->withAutoloadPaths(is_string($everyFile) ? $pathsIn($everyFile) : [])
    // Because Rector misses a changed configuration that moved
    ->withCache(RectorPathBatches::cacheDirectory().'/'.GatesCache::hashOf(__FILE__))
    // As many workers as the CI runner's 4 vCPUs and 300 s each, so concurrent checks stop timing each other out
    ->withParallel(
        timeoutSeconds: 300,
        maxNumberOfProcess: 4,
    )
    ->withImportNames(removeUnusedImports: true)
    ->withPhpSets(php85: true)
    ->withPreparedSets(
        deadCode: true,
        codeQuality: true,
    )
    ->withRules([StringClassNameToClassConstantRector::class])
    ->withSkip([
        getcwd().'/upstream',
        getcwd().'/var',
        getcwd().'/vendor',
        getcwd().'/tests/Gates/Fixtures',
    ]);
