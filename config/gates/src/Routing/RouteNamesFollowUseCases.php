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
     * @var array<string, string>
     */
    private array $declaredFunctions;

    /**
     * @param array<int|string, string> $classOfService
     * @param list<string>              $reflectedClasses
     * @param list<string>              $reflectedFunctions
     */
    public function __construct(private array $classOfService, array $reflectedClasses, array $reflectedFunctions)
    {
        // Because a service definition or a route may spell its class in another case than the class declares, only the reflected spelling counts.
        $this->declaredClasses = array_combine(array_map(strtolower(...), $reflectedClasses), $reflectedClasses);
        $this->declaredFunctions = array_combine(array_map(strtolower(...), $reflectedFunctions), $reflectedFunctions);
    }

    /**
     * @return list<string>
     */
    public function findingsIn(RouteCollection $routes): array
    {
        $findings = [];

        foreach ($routes as $name => $route) {
            $finding = $this->findingFor($name, $route);

            if (null !== $finding) {
                $findings[] = $finding;
            }
        }

        return $findings;
    }

    /**
     * @return list<string>
     */
    public function controllerNamesIn(RouteCollection $routes): array
    {
        $names = [];

        foreach ($routes as $route) {
            $controller = $this->controllerOf($route);

            if (null !== $controller) {
                $names[] = $this->classOf($controller);
            }

            $function = $this->functionOf($route);

            if (null !== $function) {
                $names[] = $function;
            }
        }

        return array_values(array_unique($names));
    }

    private function findingFor(string $name, Route $route): ?string
    {
        $controller = $this->controllerOf($route);

        if (null === $controller) {
            return null;
        }

        // Because a function the console declares may be missing from the HTTP front controller, which then serves the service or class of that name, the route must fit every one it may resolve to.
        $candidates = array_filter([
            $this->declaredFunctions[strtolower($this->functionOf($route) ?? '')] ?? null,
            $this->declaredClasses[strtolower($this->classOf($controller))] ?? null,
        ], is_string(...));

        // Because a route served by nothing the gate can load could hide an Intakt controller behind any name, it fails closed.
        if ([] === $candidates) {
            return sprintf('Route "%s" is served by %s, which names no service or class the booted console can load: name an existing service ID or controller class, so the route name can be <module>_<use_case>.', $name, $controller);
        }

        foreach ($candidates as $candidate) {
            $finding = $this->ownFindingFor($name, $candidate);

            if (null !== $finding) {
                return $finding;
            }
        }

        return null;
    }

    private function ownFindingFor(string $name, string $candidate): ?string
    {
        // Because PHP class names ignore case, Symfony serves intakt\... just like Intakt\...
        if (0 !== strncasecmp($candidate, self::OWN_NAMESPACE, strlen(self::OWN_NAMESPACE))) {
            return null;
        }

        return $this->useCaseFindingFor($name, $candidate);
    }

    private function controllerOf(Route $route): ?string
    {
        $controller = $route->getDefault('_controller');

        // Because a route may also name its controller as [class, method], which serves the route just like Class::method.
        if (is_array($controller) && array_is_list($controller) && 2 === count($controller) && is_string($controller[0])) {
            $controller = $controller[0];
        }

        return is_string($controller) ? $this->withoutLeadingBackslash(explode('::', $controller)[0]) : null;
    }

    // Because Symfony serves a controller named by its service ID from that service's class; a name still starting with a backslash is not canonical, so it names no service even where one has that ID.
    private function classOf(string $controller): string
    {
        if (str_starts_with($controller, '\\') || !isset($this->classOfService[$controller])) {
            return $controller;
        }

        return $this->withoutLeadingBackslash($this->classOfService[$controller]);
    }

    private function functionOf(Route $route): ?string
    {
        $controller = $route->getDefault('_controller');

        return is_string($controller) && !str_contains($controller, '::') ? $this->withoutLeadingBackslash($controller) : null;
    }

    // Because the gate requires the canonical spelling, it drops at most one leading backslash, so a name with two or more stays unresolved even where Symfony would serve it.
    private function withoutLeadingBackslash(string $name): string
    {
        return str_starts_with($name, '\\') ? substr($name, 1) : $name;
    }

    private function useCaseFindingFor(string $name, string $class): ?string
    {
        if (1 !== preg_match(self::CONTROLLER, $class, $parts)) {
            return sprintf('Route "%s" is served by %s, which is not in a UseCase/<Name>/ folder directly inside its module (src/Core/<Module>/ or src/Plugin/<Module>/): move the controller into one, so the route name can be <module>_<use_case>.', $name, $class);
        }

        $expected = $this->snake($parts[1]).'_'.$this->snake($parts[2]);

        if ($expected === $name) {
            return null;
        }

        return sprintf('Route "%s" is served by %s, so it must be named "%s" (<module>_<use_case>): rename the route, or move the controller into the UseCase/<Name>/ folder the name says.', $name, $class, $expected);
    }

    private function snake(string $word): string
    {
        return new UnicodeString($word)->snake()->toString();
    }
}
