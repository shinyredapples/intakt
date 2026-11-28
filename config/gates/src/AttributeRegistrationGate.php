<?php

declare(strict_types=1);

namespace Intakt\Gates;

use Intakt\Gates\Registration\PhpRegistrations;
use Intakt\Gates\Registration\YamlRegistrations;
use PhpParser\Error;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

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

    // As Symfony's YAML loaders read them, so a file the application loads is read the same way here.
    private const int YAML_FLAGS = Yaml::PARSE_CONSTANT | Yaml::PARSE_CUSTOM_TAGS;

    public function __construct(private YamlRegistrations $yaml, private PhpRegistrations $php)
    {
    }

    public function name(): string
    {
        return 'registration';
    }

    public function run(Workspace $workspace): GateResult
    {
        try {
            $files = array_values(array_filter($workspace->repositoryFiles(), $this->isConfiguration(...)));
        } catch (ScopeFailure $failure) {
            return GateResult::failedBecause($this->name(), $failure->getMessage());
        }

        $findings = [];

        foreach ($files as $file) {
            $findings = [...$findings, ...$this->findingsIn($workspace, $file)];
        }

        return [] === $findings ? GateResult::passed($this->name()) : GateResult::withFindings($this->name(), $findings);
    }

    private function isConfiguration(string $path): bool
    {
        if (self::KERNEL === $path) {
            return true;
        }

        return str_starts_with($path, self::CONFIG) && !str_starts_with($path, self::GATES_CONFIG) && in_array(pathinfo($path, PATHINFO_EXTENSION), ['yaml', 'yml', 'php'], true);
    }

    /**
     * @return list<string>
     */
    private function findingsIn(Workspace $workspace, string $file): array
    {
        $path = $workspace->root.'/'.$file;
        $contents = is_file($path) && is_readable($path) ? file_get_contents($path) : false;

        if (false === $contents) {
            return [$file.': not readable, so the routes and commands it registers cannot be read'];
        }

        return 'php' === pathinfo($file, PATHINFO_EXTENSION) ? $this->phpFindings($file, $contents) : $this->yamlFindings($file, $contents);
    }

    /**
     * @return list<string>
     */
    private function phpFindings(string $file, string $code): array
    {
        try {
            return $this->php->in($file, $code);
        } catch (Error $error) {
            return [$file.': not valid PHP, so the routes and commands it registers cannot be read: '.$error->getMessage()];
        }
    }

    /**
     * @return list<string>
     */
    private function yamlFindings(string $file, string $yaml): array
    {
        try {
            $parsed = Yaml::parse($yaml, self::YAML_FLAGS);
        } catch (ParseException $exception) {
            return [$file.': not valid YAML, so the routes and commands it registers cannot be read: '.$exception->getMessage()];
        }

        if (!is_array($parsed)) {
            return [];
        }

        $isRouteFile = in_array($file, self::ROUTE_FILES, true) || str_starts_with($file, self::ROUTE_FOLDER);

        return $isRouteFile ? $this->yaml->inRoutes($file, $parsed) : $this->yaml->inServices($file, $parsed);
    }
}
