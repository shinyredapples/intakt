<?php

declare(strict_types=1);

namespace Intakt\Gates\Registration;

final readonly class YamlRoutes
{
    public const string ENVIRONMENT_PREFIX = 'when@';

    public function __construct(private ApplicationClass $application)
    {
    }

    /**
     * @param array<mixed> $routes
     *
     * @return list<string>
     */
    public function in(string $file, array $routes, ServiceClasses $services): array
    {
        $findings = [];

        foreach ($this->routesOf($routes) as [$name, $route]) {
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
     * @return list<ConfigImport>
     */
    public function importsIn(array $routes): array
    {
        $imports = [];

        foreach ($this->routesOf($routes) as [, $route]) {
            if (is_string($route['resource'] ?? null)) {
                $imports[] = new ConfigImport($route['resource'], $route['type'] ?? null);
            }
        }

        return $imports;
    }

    // Because a when@<env> key holds the routes of one environment, its routes count like the others; each keeps its own entry, so a same-named route of another environment hides none.
    /**
     * @param array<mixed> $routes
     *
     * @return list<array{array-key, array<mixed>}>
     */
    private function routesOf(array $routes): array
    {
        $found = [];

        foreach ($routes as $name => $route) {
            if (!is_array($route)) {
                continue;
            }

            $found = str_starts_with((string) $name, self::ENVIRONMENT_PREFIX) ? [...$found, ...$this->routesOf($route)] : [...$found, [$name, $route]];
        }

        return $found;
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
}
