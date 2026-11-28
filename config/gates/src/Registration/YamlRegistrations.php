<?php

declare(strict_types=1);

namespace Intakt\Gates\Registration;

final readonly class YamlRegistrations
{
    private const string ENVIRONMENT_PREFIX = 'when@';

    public function __construct(private ApplicationClass $application)
    {
    }

    /**
     * @param array<mixed> $routes
     *
     * @return list<string>
     */
    public function inRoutes(string $file, array $routes): array
    {
        $findings = [];

        foreach ($routes as $name => $route) {
            if (!is_array($route)) {
                continue;
            }

            if (str_starts_with((string) $name, self::ENVIRONMENT_PREFIX)) {
                $findings = [...$findings, ...$this->inRoutes($file, $route)];

                continue;
            }

            $controller = $this->controllerOf($route);

            if (is_string($controller) && $this->application->isNamedBy($controller)) {
                $findings[] = sprintf('%s: route "%s" registers %s in config; %s', $file, $name, $controller, ApplicationClass::ROUTE_RULE);
            }
        }

        return $findings;
    }

    /**
     * @param array<mixed> $configuration
     *
     * @return list<string>
     */
    public function inServices(string $file, array $configuration): array
    {
        $findings = is_array($configuration['services'] ?? null) ? $this->inServiceDefinitions($file, $configuration['services']) : [];

        foreach ($configuration as $key => $environment) {
            if (str_starts_with((string) $key, self::ENVIRONMENT_PREFIX) && is_array($environment)) {
                $findings = [...$findings, ...$this->inServices($file, $environment)];
            }
        }

        return $findings;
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
        $findings = [];

        foreach ($services as $id => $definition) {
            if (!is_array($definition)) {
                continue;
            }

            $id = (string) $id;
            $findings = [...$findings, ...match ($id) {
                // Because a default tag reaches every service of the file, it is refused whatever classes the file names.
                '_defaults' => $this->tagsACommand($definition) ? [sprintf('%s: _defaults tags every service of the file "%s"; %s', $file, ApplicationClass::COMMAND_TAG, ApplicationClass::COMMAND_RULE)] : [],
                '_instanceof' => $this->inInstanceofDefinitions($file, $definition),
                default => $this->inServiceDefinition($file, $id, $definition),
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
     * @param array<mixed> $definition
     *
     * @return list<string>
     */
    private function inServiceDefinition(string $file, string $id, array $definition): array
    {
        $class = $definition['class'] ?? $id;

        if (!is_string($class) || !$this->application->isNamedBy($class) || !$this->tagsACommand($definition)) {
            return [];
        }

        return [sprintf('%s: service "%s" registers %s as a console command in config; %s', $file, $id, $class, ApplicationClass::COMMAND_RULE)];
    }
}
