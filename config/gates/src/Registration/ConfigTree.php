<?php

declare(strict_types=1);

namespace Intakt\Gates\Registration;

use Intakt\Gates\Workspace;

// Because Symfony loads every file a service file imports as services, and every file a route file imports as routes, wherever in the repository it sits, the tree follows each import once from the config files already read.
final readonly class ConfigTree
{
    public const array EXTENSIONS = ['yaml', 'yml', 'php'];

    /**
     * @param list<string>              $repositoryFiles
     * @param array<string, ConfigFile> $read
     */
    public function __construct(private Workspace $workspace, private array $repositoryFiles, private array $read, private ConfigFiles $files)
    {
    }

    /**
     * @param list<string>                             $starts
     * @param callable(ConfigFile): list<ConfigImport> $importsOf
     *
     * @return array<string, ConfigFile>
     */
    public function walkedFrom(array $starts, callable $importsOf): array
    {
        $queue = $starts;
        $walked = [];

        while ([] !== $queue) {
            $file = array_shift($queue);

            if (!isset($walked[$file])) {
                $walked[$file] = $this->read[$file] ?? $this->files->read($this->workspace, $file);
                $queue = [...$queue, ...$this->importedBy($walked[$file], $importsOf($walked[$file]))];
            }
        }

        return $walked;
    }

    /**
     * @param list<ConfigImport> $imports
     *
     * @return list<string>
     */
    private function importedBy(ConfigFile $config, array $imports): array
    {
        $files = array_merge([], ...array_map(fn (ConfigImport $import): array => $import->filesFrom($config->path, $this->repositoryFiles), $imports));

        return array_values(array_filter($files, static fn (string $file): bool => in_array(pathinfo($file, PATHINFO_EXTENSION), self::EXTENSIONS, true)));
    }
}
