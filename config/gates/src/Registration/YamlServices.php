<?php

declare(strict_types=1);

namespace Intakt\Gates\Registration;

final readonly class YamlServices
{
    private const string ENVIRONMENT_PREFIX = 'when@';

    private const string ALIAS_PREFIX = '@';

    public function __construct(private ApplicationClass $application)
    {
    }

    /**
     * @param array<mixed> $configuration
     *
     * @return list<string>
     */
    public function in(string $file, array $configuration): array
    {
        $findings = [];

        foreach ($this->serviceMapsOf($configuration) as $services) {
            $findings = [...$findings, ...$this->inServiceDefinitions($file, $services)];
        }

        return $findings;
    }

    /**
     * @param array<mixed> $configuration
     */
    public function classesIn(array $configuration): ServiceClasses
    {
        $classes = new ServiceClasses();

        foreach ($this->serviceMapsOf($configuration) as $services) {
            foreach ($services as $id => $definition) {
                $classes = $classes->and($this->classesOf((string) $id, $definition));
            }
        }

        return $classes;
    }

    // Because Symfony takes an import as a resource string or as a map with a resource and a type, at the top or under when@<env>.
    /**
     * @param array<mixed> $configuration
     *
     * @return list<ConfigImport>
     */
    public function importsIn(array $configuration): array
    {
        $imports = [];

        foreach ($this->sectionsOf($configuration, 'imports') as $section) {
            foreach ($section as $import) {
                $resource = is_array($import) ? $import['resource'] ?? null : $import;

                if (is_string($resource)) {
                    $imports[] = new ConfigImport($resource, is_array($import) ? $import['type'] ?? null : null);
                }
            }
        }

        return $imports;
    }

    /**
     * @param array<mixed> $configuration
     *
     * @return list<array<mixed>>
     */
    private function serviceMapsOf(array $configuration): array
    {
        return $this->sectionsOf($configuration, 'services');
    }

    // Because a when@<env> key holds the configuration of one environment, its sections count like the others.
    /**
     * @param array<mixed> $configuration
     *
     * @return list<array<mixed>>
     */
    private function sectionsOf(array $configuration, string $section): array
    {
        $sections = is_array($configuration[$section] ?? null) ? [$configuration[$section]] : [];

        foreach ($configuration as $key => $environment) {
            if (str_starts_with((string) $key, self::ENVIRONMENT_PREFIX) && is_array($environment)) {
                $sections = [...$sections, ...$this->sectionsOf($environment, $section)];
            }
        }

        return $sections;
    }

    /**
     * @param array<mixed> $services
     *
     * @return list<string>
     */
    private function inServiceDefinitions(string $file, array $services): array
    {
        // Because Symfony adds the tags of _defaults to every service the file defines, an Intakt service of the file is then tagged as a command too.
        $defaultTags = is_array($services['_defaults'] ?? null) && is_array($services['_defaults']['tags'] ?? null) ? $services['_defaults']['tags'] : [];
        $findings = [];

        foreach ($services as $id => $definition) {
            $id = (string) $id;
            $findings = [...$findings, ...match ($id) {
                '_defaults' => [],
                '_instanceof' => is_array($definition) ? $this->inInstanceofDefinitions($file, $definition) : [],
                default => $this->inServiceDefinition($file, $id, $this->withTags($definition, $defaultTags)),
            }];
        }

        return $findings;
    }

    /**
     * @param array<mixed> $definitions
     *
     * @return list<string>
     */
    private function inInstanceofDefinitions(string $file, array $definitions): array
    {
        $findings = [];

        foreach ($definitions as $type => $definition) {
            if (is_array($definition) && $this->application->isNamedBy((string) $type) && $this->tagsACommand($definition)) {
                $findings[] = sprintf('%s: _instanceof %s tags its services "%s"; %s', $file, $type, ApplicationClass::COMMAND_TAG, ApplicationClass::COMMAND_RULE);
            }
        }

        return $findings;
    }

    /**
     * @param array<mixed> $definition
     */
    private function tagsACommand(array $definition): bool
    {
        $tags = $definition['tags'] ?? [];

        if (!is_array($tags)) {
            return false;
        }

        // Because Symfony takes a tag as its name, as a map with a name key, or as a map keyed by its name.
        return array_any($tags, static fn (mixed $tag): bool => ApplicationClass::COMMAND_TAG === $tag
            || (is_array($tag) && (ApplicationClass::COMMAND_TAG === ($tag['name'] ?? null) || array_key_exists(ApplicationClass::COMMAND_TAG, $tag))));
    }

    // Because "Foo: ~" defines the service Foo just like an empty map does, while an "@id" string is an alias that defines nothing.
    /**
     * @param array<mixed> $defaultTags
     *
     * @return array<mixed>|null
     */
    private function withTags(mixed $definition, array $defaultTags): ?array
    {
        $definition ??= [];

        if (!is_array($definition)) {
            return null;
        }

        return [...$definition, 'tags' => [...$defaultTags, ...(is_array($definition['tags'] ?? null) ? $definition['tags'] : [])]];
    }

    /**
     * @param array<mixed>|null $definition
     *
     * @return list<string>
     */
    private function inServiceDefinition(string $file, string $id, ?array $definition): array
    {
        $class = $definition['class'] ?? $id;

        if (null === $definition || !is_string($class) || !$this->application->isNamedBy($class) || !$this->tagsACommand($definition)) {
            return [];
        }

        return [sprintf('%s: service "%s" registers %s as a console command in config; %s', $file, $id, $class, ApplicationClass::COMMAND_RULE)];
    }

    private function classesOf(string $id, mixed $definition): ServiceClasses
    {
        $alias = match (true) {
            is_string($definition) && str_starts_with($definition, self::ALIAS_PREFIX) => substr($definition, strlen(self::ALIAS_PREFIX)),
            is_array($definition) && is_string($definition['alias'] ?? null) => $definition['alias'],
            default => null,
        };

        if (null !== $alias) {
            return new ServiceClasses([], [$id => $alias]);
        }

        return is_array($definition) && is_string($definition['class'] ?? null) ? new ServiceClasses([$id => $definition['class']]) : new ServiceClasses();
    }
}
