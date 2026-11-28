<?php

declare(strict_types=1);

namespace Intakt\Gates;

use Intakt\Gates\Registration\ConfigFile;
use Intakt\Gates\Registration\PhpRegistrations;
use Intakt\Gates\Registration\ServiceClasses;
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

    private const array EXTENSIONS = ['yaml', 'yml', 'php'];

    // Symfony evaluates !php/const and !php/enum, which autoloads the named class from the checked tree and runs its file; this static gate needs no constant's value, so each tag is read as the plain string it is written as.
    private const string CONSTANT_TAG = '#!php/(?:const|enum)[ \t]+[\w\\\\]+(?:::\w+)?(?:->\w+)?#';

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
            $repositoryFiles = $workspace->repositoryFiles();
        } catch (ScopeFailure $failure) {
            return GateResult::failedBecause($this->name(), $failure->getMessage());
        }

        $read = [];

        foreach (array_filter($repositoryFiles, $this->isConfiguration(...)) as $file) {
            $read[$file] = $this->read($workspace, $file);
        }

        $services = array_reduce($read, $this->withServiceClassesOf(...), new ServiceClasses());
        $findings = [];

        foreach ($read as $config) {
            $findings = [...$findings, ...$this->findingsIn($config, $services)];
        }

        return $this->withRouteFindings($workspace, $repositoryFiles, $read, $services, $findings);
    }

    private function isConfiguration(string $path): bool
    {
        if (self::KERNEL === $path) {
            return true;
        }

        return str_starts_with($path, self::CONFIG) && !str_starts_with($path, self::GATES_CONFIG) && $this->isReadable($path);
    }

    private function isReadable(string $path): bool
    {
        return in_array(pathinfo($path, PATHINFO_EXTENSION), self::EXTENSIONS, true);
    }

    private function isRouteFile(string $path): bool
    {
        return in_array($path, self::ROUTE_FILES, true) || str_starts_with($path, self::ROUTE_FOLDER);
    }

    private function read(Workspace $workspace, string $file): ConfigFile
    {
        $path = $workspace->root.'/'.$file;
        $contents = is_file($path) && is_readable($path) ? file_get_contents($path) : false;

        if (false === $contents) {
            return ConfigFile::unread($file, $file.': not readable, so the routes and commands it registers cannot be read');
        }

        return 'php' === pathinfo($file, PATHINFO_EXTENSION) ? $this->readPhp($file, $contents) : $this->readYaml($file, $contents);
    }

    private function readPhp(string $file, string $code): ConfigFile
    {
        try {
            return ConfigFile::ofPhp($file, $this->php->parsed($code));
        } catch (Error $error) {
            return ConfigFile::unread($file, $file.': not valid PHP, so the routes and commands it registers cannot be read: '.$error->getMessage());
        }
    }

    private function readYaml(string $file, string $yaml): ConfigFile
    {
        try {
            $parsed = Yaml::parse((string) preg_replace(self::CONSTANT_TAG, "'\$0'", $yaml), Yaml::PARSE_CUSTOM_TAGS);
        } catch (ParseException $exception) {
            return ConfigFile::unread($file, $file.': not valid YAML, so the routes and commands it registers cannot be read: '.$exception->getMessage());
        }

        return ConfigFile::ofYaml($file, is_array($parsed) ? $parsed : []);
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
     * Leaves the routes of YAML files to withRouteFindings(), because only it knows which files are loaded as routes.
     *
     * @return list<string>
     */
    private function findingsIn(ConfigFile $config, ServiceClasses $services): array
    {
        return match (true) {
            null !== $config->failure => [$config->failure],
            null !== $config->php => $this->php->in($config->path, $config->php, $services),
            null !== $config->yaml && !$this->isRouteFile($config->path) => $this->yaml->inServices($config->path, $config->yaml),
            default => [],
        };
    }

    /**
     * Reads the route files and every route file they import, wherever in the repository it sits, because Symfony loads an imported file as routes.
     *
     * @param list<string>              $repositoryFiles
     * @param array<string, ConfigFile> $read
     * @param list<string>              $findings
     */
    private function withRouteFindings(Workspace $workspace, array $repositoryFiles, array $read, ServiceClasses $services, array $findings): GateResult
    {
        $queue = array_values(array_filter(array_keys($read), fn (string $file): bool => self::KERNEL === $file || $this->isRouteFile($file)));
        $followed = [];

        while ([] !== $queue) {
            $file = array_shift($queue);

            if (isset($followed[$file])) {
                continue;
            }

            $followed[$file] = true;
            // A file under config/ was read above, so its failure and its PHP findings are already reported.
            $config = $read[$file] ?? $this->read($workspace, $file);
            $isImportedOnly = !isset($read[$file]);

            if (null !== $config->yaml) {
                $findings = [...$findings, ...$this->yaml->inRoutes($file, $config->yaml, $services)];
            } elseif ($isImportedOnly) {
                $findings = [...$findings, ...$this->findingsIn($config, $services)];
            }

            $imports = match (true) {
                null !== $config->yaml => $this->yaml->importsIn($config->yaml),
                null !== $config->php => $this->php->importsIn($config->php, self::KERNEL === $file),
                default => [],
            };

            foreach ($imports as $import) {
                $queue = [...$queue, ...array_filter($import->filesFrom($file, $repositoryFiles), $this->isReadable(...))];
            }
        }

        return [] === $findings ? GateResult::passed($this->name()) : GateResult::withFindings($this->name(), $findings);
    }
}
