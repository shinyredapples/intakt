<?php

declare(strict_types=1);

namespace Intakt\Gates\Routing;

use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

final readonly class OwnControllers
{
    public const string OWN_NAMESPACE = 'intakt\\';

    /**
     * @var array<string, string>
     */
    private array $declaredClasses;

    /**
     * @param array<int|string, string> $classOfService
     * @param list<string>              $reflectedClasses
     */
    public function __construct(private array $classOfService, array $reflectedClasses = [])
    {
        $declaredClasses = [];

        // Because a service definition or a route may spell its class in another case than the class declares, the reflected spelling comes last and wins.
        foreach ([...array_values($classOfService), ...$reflectedClasses] as $class) {
            $class = ltrim($class, '\\');
            $declaredClasses[strtolower($class)] = $class;
        }

        $this->declaredClasses = $declaredClasses;
    }

    /**
     * @return list<string>
     */
    public function classesIn(RouteCollection $routes): array
    {
        $classes = [];

        foreach ($routes as $route) {
            $controller = $this->classOf($route);

            if (null !== $controller) {
                $classes[strtolower($controller)] = $controller;
            }
        }

        return array_values($classes);
    }

    public function classOf(Route $route): ?string
    {
        $controller = $this->controllerClassOf($route);

        if (null === $controller) {
            return null;
        }

        $controller = $this->declaredClassOf($controller);

        // Because PHP class names ignore case, Symfony serves intakt\... just like Intakt\...
        return 0 === strncasecmp($controller, self::OWN_NAMESPACE, strlen(self::OWN_NAMESPACE)) ? $controller : null;
    }

    private function controllerClassOf(Route $route): ?string
    {
        $controller = $route->getDefault('_controller');

        // Because a route may also name its controller as [class, method], which serves the route just like Class::method.
        if (is_array($controller) && array_is_list($controller) && 2 === count($controller) && is_string($controller[0])) {
            $controller = $controller[0];
        }

        // Because a route file may write the class with a leading backslash, which names the same class.
        return is_string($controller) ? ltrim(explode('::', $controller)[0], '\\') : null;
    }

    // Because Symfony serves a controller named by its service ID from that service's class, and a class written in another case as the declared class.
    private function declaredClassOf(string $controller): string
    {
        $class = ltrim($this->classOfService[$controller] ?? $controller, '\\');

        return $this->declaredClasses[strtolower($class)] ?? $class;
    }
}
