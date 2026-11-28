<?php

declare(strict_types=1);

namespace Intakt\Gates\Routing;

use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\String\UnicodeString;

final readonly class RouteNamesFollowUseCases
{
    private const string CONTROLLER = '/^Intakt\\\\(?:Core|Plugin)\\\\(\w+)\\\\UseCase\\\\(\w+)\\\\/';

    private const string OWN_NAMESPACE = 'intakt\\';

    /**
     * @var array<string, string>
     */
    private array $declaredClasses;

    /**
     * @param array<int|string, string> $classOfService
     * @param list<string>              $reflectedClasses
     */
    public function __construct(private array $classOfService, array $reflectedClasses)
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
    public function findingsIn(RouteCollection $routes): array
    {
        $findings = [];

        foreach ($routes as $name => $route) {
            $controller = $this->ownControllerOf($route);
            $finding = null === $controller ? null : $this->findingFor($name, $controller);

            if (null !== $finding) {
                $findings[] = $finding;
            }
        }

        return $findings;
    }

    /**
     * @return list<string>
     */
    public function ownControllerClassesIn(RouteCollection $routes): array
    {
        $classes = [];

        foreach ($routes as $route) {
            $controller = $this->ownControllerOf($route);

            if (null !== $controller) {
                $classes[strtolower($controller)] = $controller;
            }
        }

        return array_values($classes);
    }

    private function ownControllerOf(Route $route): ?string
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

    private function findingFor(string $name, string $controller): ?string
    {
        if (1 !== preg_match(self::CONTROLLER, $controller, $parts)) {
            if (1 === preg_match(self::CONTROLLER.'i', $controller)) {
                return sprintf('Route "%s" is served by %s, which is no class the container knows in that spelling: write the class in the case it is declared in, so the route name can be <module>_<use_case>.', $name, $controller);
            }

            return sprintf('Route "%s" is served by %s, which is not in a UseCase/<Name>/ folder directly inside its module (src/Core/<Module>/ or src/Plugin/<Module>/): move the controller into one, so the route name can be <module>_<use_case>.', $name, $controller);
        }

        $expected = $this->snake($parts[1]).'_'.$this->snake($parts[2]);

        if ($expected === $name) {
            return null;
        }

        return sprintf('Route "%s" is served by %s, so it must be named "%s" (<module>_<use_case>): rename the route, or move the controller into the UseCase/<Name>/ folder the name says.', $name, $controller, $expected);
    }

    private function snake(string $word): string
    {
        return new UnicodeString($word)->snake()->toString();
    }
}
