<?php

declare(strict_types=1);

namespace Intakt\Gates;

use Intakt\Gates\Registration\ConfigFile;
use Intakt\Gates\Registration\ConfigFiles;
use Intakt\Gates\Registration\PhpRegistrations;
use Intakt\Gates\Registration\RouteImport;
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

        $services = array_reduce($read, $this->withServiceClassesOf(...), new ServiceClasses());
        $routeFiles = $this->routeFiles($workspace, $repositoryFiles, $read);
        $findings = [];

        // Because a route file reached only through an import is not among the config files, its failure and its PHP are judged with them here.
        foreach ([...$read, ...array_diff_key($routeFiles, $read)] as $config) {
            $findings = [...$findings, ...$this->findingsIn($config, $services)];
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

    // Because Symfony loads every file a route file imports as routes, wherever in the repository it sits, the walk follows each import once.
    /**
     * @param list<string>              $repositoryFiles
     * @param array<string, ConfigFile> $read
     *
     * @return array<string, ConfigFile>
     */
    private function routeFiles(Workspace $workspace, array $repositoryFiles, array $read): array
    {
        $queue = array_values(array_filter(array_keys($read), fn (string $file): bool => self::KERNEL === $file || $this->isRouteFile($file)));
        $routeFiles = [];

        while ([] !== $queue) {
            $file = array_shift($queue);

            if (!isset($routeFiles[$file])) {
                $routeFiles[$file] = $read[$file] ?? $this->files->read($workspace, $file);
                $queue = [...$queue, ...$this->importedBy($routeFiles[$file], $repositoryFiles)];
            }
        }

        return $routeFiles;
    }

    /**
     * @return list<string>
     */
    private function findingsIn(ConfigFile $config, ServiceClasses $services): array
    {
        return match (true) {
            null !== $config->failure => [$config->failure],
            null !== $config->php => $this->php->in($config->path, $config->php, $services),
            null !== $config->yaml && $this->isServiceFile($config->path) => $this->yaml->inServices($config->path, $config->yaml),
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

    private function isRouteFile(string $path): bool
    {
        return in_array($path, self::ROUTE_FILES, true) || str_starts_with($path, self::ROUTE_FOLDER);
    }

    /**
     * @param list<string> $repositoryFiles
     *
     * @return list<string>
     */
    private function importedBy(ConfigFile $config, array $repositoryFiles): array
    {
        $imports = match (true) {
            null !== $config->yaml => $this->yaml->importsIn($config->yaml),
            null !== $config->php && self::KERNEL === $config->path => $this->php->kernelImportsIn($config->php),
            null !== $config->php => $this->php->importsIn($config->php),
            default => [],
        };

        $files = array_merge([], ...array_map(static fn (RouteImport $import): array => $import->filesFrom($config->path, $repositoryFiles), $imports));

        return array_values(array_filter($files, $this->isConfigFormat(...)));
    }

    private function isServiceFile(string $path): bool
    {
        return $this->isConfiguration($path) && !$this->isRouteFile($path);
    }
}
