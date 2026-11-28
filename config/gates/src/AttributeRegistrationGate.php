<?php

declare(strict_types=1);

namespace Intakt\Gates;

use Intakt\Gates\Registration\ConfigFile;
use Intakt\Gates\Registration\ConfigFiles;
use Intakt\Gates\Registration\ConfigImport;
use Intakt\Gates\Registration\ConfigTree;
use Intakt\Gates\Registration\PhpRegistrations;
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

        $findings = $this->findingsOf(new ConfigTree($workspace, $repositoryFiles, $read, $this->files), $read);

        return [] === $findings ? GateResult::passed($this->name()) : GateResult::withFindings($this->name(), $findings);
    }

    private function isConfiguration(string $path): bool
    {
        if (self::KERNEL === $path) {
            return true;
        }

        return str_starts_with($path, self::CONFIG) && !str_starts_with($path, self::GATES_CONFIG) && in_array(pathinfo($path, PATHINFO_EXTENSION), ConfigTree::EXTENSIONS, true);
    }

    /**
     * @param array<string, ConfigFile> $read
     *
     * @return list<string>
     */
    private function findingsOf(ConfigTree $tree, array $read): array
    {
        $starts = array_keys($read);
        $serviceFiles = $tree->walkedFrom(array_values(array_filter($starts, $this->isServiceFile(...))), $this->serviceImportsOf(...));
        $routeFiles = $tree->walkedFrom(array_values(array_filter($starts, $this->startsRoutes(...))), $this->routeImportsOf(...));
        $services = array_reduce([...$read, ...$serviceFiles], $this->withServiceClassesOf(...), new ServiceClasses());
        $findings = [];

        // Because a file reached only through an import is not among the config files, its failure and its PHP are judged with them here.
        foreach ([...$read, ...$serviceFiles, ...$routeFiles] as $config) {
            $findings = [...$findings, ...$this->findingsIn($config, $services)];
        }

        foreach ($serviceFiles as $config) {
            $findings = [...$findings, ...$this->servicesIn($config)];
        }

        foreach ($routeFiles as $file => $config) {
            $findings = [...$findings, ...$this->routesIn($file, $config, $services)];
        }

        return $findings;
    }

    private function isServiceFile(string $path): bool
    {
        return $this->isConfiguration($path) && !$this->isRouteFile($path);
    }

    private function isRouteFile(string $path): bool
    {
        return in_array($path, self::ROUTE_FILES, true) || str_starts_with($path, self::ROUTE_FOLDER);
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

    private function startsRoutes(string $path): bool
    {
        return self::KERNEL === $path || $this->isRouteFile($path);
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

    private function withServiceClassesOf(ServiceClasses $services, ConfigFile $config): ServiceClasses
    {
        return match (true) {
            null !== $config->yaml => $services->and($this->yaml->serviceClassesIn($config->yaml)),
            null !== $config->php => $services->and($this->php->serviceClassesIn($config->php)),
            default => $services,
        };
    }

    /**
     * @return list<string>
     */
    private function findingsIn(ConfigFile $config, ServiceClasses $services): array
    {
        return match (true) {
            null !== $config->failure => [$config->failure],
            null !== $config->php => $this->php->in($config->path, $config->php, $services),
            default => [],
        };
    }

    /**
     * @return list<string>
     */
    private function servicesIn(ConfigFile $config): array
    {
        return null === $config->yaml ? [] : $this->yaml->inServices($config->path, $config->yaml);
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
}
