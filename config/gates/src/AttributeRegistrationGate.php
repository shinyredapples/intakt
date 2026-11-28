<?php

declare(strict_types=1);

namespace Intakt\Gates;

use Intakt\Gates\Registration\ConfigFile;
use Intakt\Gates\Registration\ConfigFiles;
use Intakt\Gates\Registration\PhpRegistrations;
use Intakt\Gates\Registration\ConfigImport;
use Intakt\Gates\Registration\ServiceClasses;
use Intakt\Gates\Registration\YamlRegistrations;

// Refuses routes and console commands of Intakt classes registered in config, because they are declared with #[Route] and #[AsCommand] on the class; the attribute loaders and vendor routes stay allowed.
final readonly class AttributeRegistrationGate implements Gate
{
    private const string CONFIG = 'config/';

    // Because the gates' own configuration registers nothing in the application.
    private const string GATES_CONFIG = 'config/gates/';

    // Because MicroKernelTrait lets the kernel configure routes and services in PHP like a config file.
    private const string KERNEL = 'src/Kernel.php';

    private const array ROUTE_FILES = ['config/routes.yaml', 'config/routes.yml'];

    private const string ROUTE_FOLDER = 'config/routes/';

    private const array EXTENSIONS = ['yaml', 'yml', 'php'];

    public function __construct(private YamlRegistrations $yaml, private PhpRegistrations $php, private ConfigFiles $files)
    {
    }

    public function name(): string
    {
        return 'registration';
    }

    public function run(Workspace $workspace): GateResult
    {
        try {
            $repositoryFiles = $workspace->repositoryFiles();
        } catch (ScopeFailure $failure) {
            return GateResult::failedBecause($this->name(), $failure->getMessage());
        }

        $read = [];

        foreach (array_filter($repositoryFiles, $this->isConfiguration(...)) as $file) {
            $read[$file] = $this->files->read($workspace, $file);
        }

        $starts = array_keys($read);
        $serviceFiles = $this->walk($workspace, $repositoryFiles, $read, array_values(array_filter($starts, $this->isServiceFile(...))), $this->serviceImportsOf(...));
        $routeFiles = $this->walk($workspace, $repositoryFiles, $read, array_values(array_filter($starts, fn (string $file): bool => self::KERNEL === $file || $this->isRouteFile($file))), $this->routeImportsOf(...));
        $services = array_reduce([...$read, ...$serviceFiles], $this->withServiceClassesOf(...), new ServiceClasses());
        $findings = [];

        // Because a file reached only through an import is not among the config files, its failure and its PHP are judged with them here.
        foreach ([...$read, ...$serviceFiles, ...$routeFiles] as $config) {
            $findings = [...$findings, ...$this->findingsIn($config, $services, isset($serviceFiles[$config->path]))];
        }

        foreach ($routeFiles as $file => $config) {
            $findings = [...$findings, ...$this->routesIn($file, $config, $services)];
        }

        return [] === $findings ? GateResult::passed($this->name()) : GateResult::withFindings($this->name(), $findings);
    }

    private function isConfiguration(string $path): bool
    {
        if (self::KERNEL === $path) {
            return true;
        }

        return str_starts_with($path, self::CONFIG) && !str_starts_with($path, self::GATES_CONFIG) && $this->isConfigFormat($path);
    }

    private function isConfigFormat(string $path): bool
    {
        return in_array(pathinfo($path, PATHINFO_EXTENSION), self::EXTENSIONS, true);
    }

    private function withServiceClassesOf(ServiceClasses $services, ConfigFile $config): ServiceClasses
    {
        return match (true) {
            null !== $config->yaml => $services->and($this->yaml->serviceClassesIn($config->yaml)),
            null !== $config->php => $services->and($this->php->serviceClassesIn($config->php)),
            default => $services,
        };
    }

    private function isServiceFile(string $path): bool
    {
        return $this->isConfiguration($path) && !$this->isRouteFile($path);
    }

    private function isRouteFile(string $path): bool
    {
        return in_array($path, self::ROUTE_FILES, true) || str_starts_with($path, self::ROUTE_FOLDER);
    }

    // Because Symfony loads every file a service file imports as services, and every file a route file imports as routes, wherever in the repository it sits, the walk follows each import once.
    /**
     * @param list<string>                                 $repositoryFiles
     * @param array<string, ConfigFile>                    $read
     * @param list<string>                                 $starts
     * @param callable(ConfigFile): list<ConfigImport> $importsOf
     *
     * @return array<string, ConfigFile>
     */
    private function walk(Workspace $workspace, array $repositoryFiles, array $read, array $starts, callable $importsOf): array
    {
        $queue = $starts;
        $walked = [];

        while ([] !== $queue) {
            $file = array_shift($queue);

            if (!isset($walked[$file])) {
                $walked[$file] = $read[$file] ?? $this->files->read($workspace, $file);
                $queue = [...$queue, ...$this->importedBy($walked[$file], $importsOf($walked[$file]), $repositoryFiles)];
            }
        }

        return $walked;
    }

    /**
     * @return list<ConfigImport>
     */
    private function serviceImportsOf(ConfigFile $config): array
    {
        return match (true) {
            null !== $config->yaml => $this->yaml->serviceImportsIn($config->yaml),
            null !== $config->php && self::KERNEL === $config->path => $this->php->kernelServiceImportsIn($config->php),
            null !== $config->php => $this->php->importsIn($config->php),
            default => [],
        };
    }

    /**
     * @return list<ConfigImport>
     */
    private function routeImportsOf(ConfigFile $config): array
    {
        return match (true) {
            null !== $config->yaml => $this->yaml->routeImportsIn($config->yaml),
            null !== $config->php && self::KERNEL === $config->path => $this->php->kernelRouteImportsIn($config->php),
            null !== $config->php => $this->php->importsIn($config->php),
            default => [],
        };
    }

    /**
     * @return list<string>
     */
    private function findingsIn(ConfigFile $config, ServiceClasses $services, bool $isServiceFile): array
    {
        return match (true) {
            null !== $config->failure => [$config->failure],
            null !== $config->php => $this->php->in($config->path, $config->php, $services),
            null !== $config->yaml && $isServiceFile => $this->yaml->inServices($config->path, $config->yaml),
            default => [],
        };
    }

    /**
     * @return list<string>
     */
    private function routesIn(string $file, ConfigFile $config, ServiceClasses $services): array
    {
        return match (true) {
            null !== $config->yaml => $this->yaml->inRoutes($file, $config->yaml, $services),
            null !== $config->php => $this->php->inRoutes($file, $config->php, $services),
            default => [],
        };
    }

    /**
     * @param list<ConfigImport> $imports
     * @param list<string>       $repositoryFiles
     *
     * @return list<string>
     */
    private function importedBy(ConfigFile $config, array $imports, array $repositoryFiles): array
    {
        $files = array_merge([], ...array_map(static fn (ConfigImport $import): array => $import->filesFrom($config->path, $repositoryFiles), $imports));

        return array_values(array_filter($files, $this->isConfigFormat(...)));
    }
}
