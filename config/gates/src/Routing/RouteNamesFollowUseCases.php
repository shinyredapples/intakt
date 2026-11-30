<?php

declare(strict_types=1);

namespace Intakt\Gates\Routing;

use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

final readonly class RouteNamesFollowUseCases
{
    private UseCaseRouteNames $useCases;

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
     * @param array<array-key, string>  $reflectedClasses
     * @param list<string>              $reflectedFunctions
     */
    public function __construct(private array $classOfService, array $reflectedClasses, array $reflectedFunctions)
    {
        $declaredClasses = [];

        // Because a service definition or a route may spell its class in another case than the class declares, or name it through a class alias, and may name a class that cannot be loaded, only the reflected name counts; PHP keeps a numeric name such as "123" as an integer key, so it is cast back.
        foreach ($reflectedClasses as $used => $declared) {
            // Because PHP loads a class under a name with a leading backslash too, the hook resolves one the gate keeps unresolved: a name still starting with a backslash after the one dropped is not canonical.
            if (!str_starts_with((string) $used, '\\')) {
                $declaredClasses[strtolower((string) $used)] = $declared;
            }
        }

        $this->declaredClasses = $declaredClasses;
        $this->useCases = new UseCaseRouteNames();
        $this->declaredFunctions = array_combine(array_map(strtolower(...), $reflectedFunctions), $reflectedFunctions);
    }

    /**
     * @return array<int|string, string>|null
     */
    public static function classOfServiceFrom(mixed ...$listings): ?array
    {
        $definitions = [];
        $aliases = [];

        foreach ($listings as $listed) {
            if (!is_array($listed) || !is_array($listed['definitions'] ?? null) || !is_array($listed['aliases'] ?? [])) {
                return null;
            }

            $definitions += $listed['definitions'];
            $aliases += $listed['aliases'] ?? [];
        }

        // Because a visible alias may point at a hidden definition and the other way round, both listings are joined before aliases are resolved.
        $classes = self::definedClasses($definitions);

        return $classes + self::aliasedClasses($aliases, $classes);
    }

    /**
     * @return list<string>
     */
    public function findingsIn(RouteCollection $routes): array
    {
        // Because the collection keeps its routes in a PHP array, which turns a route name such as "123" into an integer key, whatever its docblock says.
        /** @var array<int|string, Route> $all */
        $all = $routes->all();
        $findings = array_map(fn (int|string $name): ?string => $this->findingFor((string) $name, $all[$name]) ?? $this->numericNameFindingFor($name), array_keys($all));

        return array_values(array_filter($findings, is_string(...)));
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

        $declaredFunction = $this->declaredFunctions[strtolower($this->functionOf($route) ?? '')] ?? null;
        $usedClass = $this->classOf($controller);
        $declaredClass = $this->declaredClasses[strtolower($usedClass)] ?? null;
        // Because a function the console declares may be missing from the HTTP front controller, which then serves the service or class of that name, a function never excuses a service ID; a Class::method or [class, method] controller names no function at all.
        $excusingFunction = $this->isServiceId($controller) ? null : $declaredFunction;

        // Because a route served by nothing the gate can load could hide an Intakt controller behind any name, it fails closed.
        if (null === ($declaredClass ?? $excusingFunction)) {
            return sprintf('Route "%s" is served by %s, which names no service or class the booted console can load: name an existing service ID or controller class, so the route name can be <module>_<use_case>.', $name, $controller);
        }

        // Because Symfony may serve the route from either where both resolve, the route must fit both.
        $finding = null === $declaredFunction ? null : $this->ownFindingFor($name, $declaredFunction);

        if (null !== $finding || null === $declaredClass) {
            return $finding;
        }

        return $this->useCases->classFindingFor($name, $usedClass, $declaredClass);
    }

    // Because a numeric name is no <module>_<use_case> name and reaches every reader as an integer key, it is refused whatever serves the route.
    private function numericNameFindingFor(int|string $name): ?string
    {
        return is_int($name) ? sprintf('Route "%d" has a numeric name, which PHP keeps as an integer array key: give it a name with letters, <module>_<use_case> for an Intakt controller.', $name) : null;
    }

    /**
     * @param array<mixed> $definitions
     *
     * @return array<int|string, string>
     */
    private static function definedClasses(array $definitions): array
    {
        $classes = [];

        // Because JSON decoding turns a numeric service ID such as "123" into an integer key, which still names a service.
        foreach ($definitions as $id => $definition) {
            if (is_array($definition) && is_string($definition['class'] ?? null)) {
                $classes[$id] = $definition['class'];
            }
        }

        return $classes;
    }

    /**
     * @param array<mixed>              $aliases
     * @param array<int|string, string> $classes
     *
     * @return array<int|string, string>
     */
    private static function aliasedClasses(array $aliases, array $classes): array
    {
        $aliased = [];

        // Because the compiled container points every alias straight at a definition, even one declared as an alias of an alias.
        foreach ($aliases as $id => $alias) {
            $target = is_array($alias) ? ($alias['service'] ?? null) : null;

            if (is_string($target) && isset($classes[$target])) {
                $aliased[$id] = $classes[$target];
            }
        }

        return $aliased;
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
        return $this->isServiceId($controller) ? $this->withoutLeadingBackslash($this->classOfService[$controller]) : $controller;
    }

    private function isServiceId(string $controller): bool
    {
        return !str_starts_with($controller, '\\') && isset($this->classOfService[$controller]);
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

    private function ownFindingFor(string $name, string $candidate): ?string
    {
        return $this->useCases->isOwn($candidate) ? $this->useCases->findingFor($name, $candidate) : null;
    }
}
