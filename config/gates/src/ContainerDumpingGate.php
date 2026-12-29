<?php

declare(strict_types=1);

namespace Intakt\Gates;

// Because dumping the test container boots the analysed tree's kernel, this gate runs the change's code.
final readonly class ContainerDumpingGate implements RunsTheChangesCode
{
    // Because a debug kernel dumps its compiled container as XML beside the compiled class, where phpstan-symfony reads the service ids and parameter types.
    private const string CONTAINER_XML = '/test/Intakt_KernelTestDebugContainer.xml';

    public function __construct(private Gate $analysis)
    {
    }

    public static function containerXml(string $root): string
    {
        return self::cacheDirectory($root).self::CONTAINER_XML;
    }

    public function name(): string
    {
        return $this->analysis->name();
    }

    public function run(Workspace $workspace): GateResult
    {
        // Because an invalid worker cap fails the gate in its own words, before the container is dumped and before PHPStan reads the setting.
        try {
            PhpStanWorkers::fromEnvironment();
        } catch (ScopeFailure $failure) {
            return GateResult::failedBecause($this->name(), $failure->getMessage());
        }

        // Because the analysed tree's own services are the ones its callers must match, its console dumps the container, never this checkout's.
        $console = $workspace->root.'/bin/console';

        if (!is_file($console)) {
            return GateResult::failedBecause($this->name(), 'bin/console not found, so the test container cannot be dumped');
        }

        $dump = $this->dumpTestContainer($workspace, $console);

        if (!$dump->succeeded()) {
            return GateResult::failedBecause($this->name(), 'the test container could not be dumped: '.$dump->firstErrorLine());
        }

        return $this->analysis->run($workspace);
    }

    // Because a cache the caller's APP_CACHE_DIR names (each test worker sets one) can hold another tree's container, which a debug kernel keeps as fresh since its .meta file names that tree's files, the dump goes into the analysed tree's own cache.
    private static function cacheDirectory(string $root): string
    {
        return $root.'/var/cache';
    }

    private function dumpTestContainer(Workspace $workspace, string $console): ProcessResult
    {
        // Because a fresh cache is not compiled again, a dump that is gone comes back only when the cache is cleared.
        $command = is_file(self::containerXml($workspace->root)) ? 'cache:warmup' : 'cache:clear';
        // Because the kernel compiles the container and its XML dump into APP_BUILD_DIR when the caller sets one, away from the cache this gate reads, the build directory is pinned with the cache directory; the caller's debug or verbosity setting would skip the XML dump or silence the reason.
        $cache = self::cacheDirectory($workspace->root);
        $environment = ['APP_CACHE_DIR' => $cache, 'APP_BUILD_DIR' => $cache, 'APP_DEBUG' => '1', 'SHELL_VERBOSITY' => false];

        return $workspace->command([PHP_BINARY, $console, $command, '--env=test', '--no-optional-warmers', '--no-ansi', '--no-interaction'], $environment);
    }
}
