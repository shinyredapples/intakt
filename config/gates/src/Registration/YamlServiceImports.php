<?php

declare(strict_types=1);

namespace Intakt\Gates\Registration;

final readonly class YamlServiceImports
{
    public function __construct(private YamlSections $sections)
    {
    }

    /**
     * @param array<mixed> $configuration
     *
     * @return list<ConfigImport>
     */
    public function in(array $configuration): array
    {
        $imports = [];

        foreach ($this->sections->of($configuration, 'imports') as $section) {
            $imports = [...$imports, ...array_values(array_filter(array_map($this->importOf(...), $section)))];
        }

        return $imports;
    }

    // Because Symfony takes an import as a resource string or as a map with a resource and a type.
    private function importOf(mixed $import): ?ConfigImport
    {
        return match (true) {
            is_string($import) => new ConfigImport($import, null),
            is_array($import) && is_string($import['resource'] ?? null) => new ConfigImport($import['resource'], $import['type'] ?? null),
            default => null,
        };
    }
}
