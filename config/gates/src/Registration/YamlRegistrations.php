<?php

declare(strict_types=1);

namespace Intakt\Gates\Registration;

final readonly class YamlRegistrations
{
    public function __construct(private YamlRoutes $routes, private YamlServices $services, private YamlServiceImports $serviceImports)
    {
    }

    /**
     * @param array<mixed> $routes
     *
     * @return list<string>
     */
    public function inRoutes(string $file, array $routes, ServiceClasses $services): array
    {
        return $this->routes->in($file, $routes, $services);
    }

    /**
     * @param array<mixed> $routes
     *
     * @return list<ConfigImport>
     */
    public function routeImportsIn(array $routes): array
    {
        return $this->routes->importsIn($routes);
    }

    /**
     * @param array<mixed> $configuration
     *
     * @return list<ConfigImport>
     */
    public function serviceImportsIn(array $configuration): array
    {
        return $this->serviceImports->in($configuration);
    }

    /**
     * @param array<mixed> $configuration
     *
     * @return list<string>
     */
    public function inServices(string $file, array $configuration): array
    {
        return $this->services->in($file, $configuration);
    }

    /**
     * @param array<mixed> $configuration
     */
    public function serviceClassesIn(array $configuration): ServiceClasses
    {
        return $this->services->classesIn($configuration);
    }
}
