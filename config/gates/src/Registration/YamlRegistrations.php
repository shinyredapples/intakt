<?php

declare(strict_types=1);

namespace Intakt\Gates\Registration;

final readonly class YamlRegistrations
{
    private const string ENVIRONMENT_PREFIX = 'when@';

    private const string ALIAS_PREFIX = '@';

    public function __construct(private ApplicationClass $application)
    {
    }

    /**
     * @param array<mixed> $routes
     *
     * @return list<string>
     */
    public function inRoutes(string $file, array $routes, ServiceClasses $services): array
    {
        $findings = [];

        foreach ($this->routesOf($routes) as $name => $route) {
            $controller = $this->controllerOf($route);

            if (is_string($controller) && $this->application->isNamedBy($services->classOf($controller))) {
                $findings[] = sprintf('%s: route "%s" registers %s in config; %s', $file, $name, $services->describe($controller), ApplicationClass::ROUTE_RULE);
            }
        }

        return $findings;
    }

    /**
     * @param array<mixed> $routes
     *
     * @return list<RouteImport>
     */
    public function importsIn(array $routes): array
    {
        $imports = [];

        foreach ($this->routesOf($routes) as $route) {
            if (is_string($route['resource'] ?? null)) {
                $imports[] = new RouteImport($route['resource'], $route['type'] ?? null);
            }
        }

        return $imports;
    }

    /**
     * @param array<mixed> $configuration
     *
     * @return list<string>
     */
    public function inServices(string $file, array $configuration): array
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
    public function serviceClassesIn(array $configuration): ServiceClasses
    {
        $classes = [];
        $aliases = [];

        foreach ($this->serviceMapsOf($configuration) as $services) {
            foreach ($services as $id => $definition) {
                $alias = match (true) {
                    is_string($definition) && str_starts_with($definition, self::ALIAS_PREFIX) => substr($definition, strlen(self::ALIAS_PREFIX)),
                    is_array($definition) && is_string($definition['alias'] ?? null) => $definition['alias'],
                    default => null,
                };

                if (null !== $alias) {
                    $aliases[(string) $id] = $alias;
                } elseif (is_array($definition) && is_string($definition['class'] ?? null)) {
                    $classes[(string) $id] = $definition['class'];
                }
            }
        }

        return new ServiceClasses($classes, $aliases);
    }

    /**
     * @param array<mixed> $routes
     *
     * @return array<array-key, array<mixed>>
     */
    private function routesOf(array $routes): array
    {
        $found = [];

        foreach ($routes as $name => $route) {
            if (!is_array($route)) {
                continue;
            }

            if (str_starts_with((string) $name, self::ENVIRONMENT_PREFIX)) {
                $found = [...$found, ...$this->routesOf($route)];

                continue;
            }

            $found[$name] = $route;
        }

        return $found;
    }

    /**
     * @param array<mixed> $configuration
     *
     * @return list<array<mixed>>
     */
    private function serviceMapsOf(array $configuration): array
    {
        $maps = is_array($configuration['services'] ?? null) ? [$configuration['services']] : [];

        foreach ($configuration as $key => $environment) {
            if (str_starts_with((string) $key, self::ENVIRONMENT_PREFIX) && is_array($environment)) {
                $maps = [...$maps, ...$this->serviceMapsOf($environment)];
            }
        }

        return $maps;
    }

    /**
     * @param array<mixed> $route
     */
    private function controllerOf(array $route): mixed
    {
        $controller = $route['controller'] ?? (is_array($route['defaults'] ?? null) ? $route['defaults']['_controller'] ?? null : null);

        // Because Symfony also takes a controller as a [class, method] list.
        return is_array($controller) ? array_first($controller) : $controller;
    }

    /**
     * @param array<mixed> $services
     *
     * @return list<string>
     */
    private function inServiceDefinitions(string $file, array $services): array
    {
        // Because a default tag reaches every service the file defines, each Intakt service of the file is then tagged as a command.
        $byDefault = is_array($services['_defaults'] ?? null) && $this->tagsACommand($services['_defaults']);
        $findings = [];

        foreach ($services as $id => $definition) {
            $id = (string) $id;
            $findings = [...$findings, ...match ($id) {
                '_defaults' => [],
                '_instanceof' => is_array($definition) ? $this->inInstanceofDefinitions($file, $definition) : [],
                default => $this->inServiceDefinition($file, $id, $definition, $byDefault),
            }];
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
     * @return list<string>
     */
    private function inServiceDefinition(string $file, string $id, mixed $definition, bool $byDefault): array
    {
        // Because "Foo: ~" defines the service Foo just like an empty map does; an "@id" string is an alias and defines nothing.
        $definition ??= [];

        if (!is_array($definition)) {
            return [];
        }

        $class = $definition['class'] ?? $id;

        if (!is_string($class) || !$this->application->isNamedBy($class) || !($byDefault || $this->tagsACommand($definition))) {
            return [];
        }

        return [sprintf('%s: service "%s" registers %s as a console command in config%s; %s', $file, $id, $class, $this->tagsACommand($definition) ? '' : ' through the "_defaults" tag', ApplicationClass::COMMAND_RULE)];
    }
}
