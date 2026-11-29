<?php

declare(strict_types=1);

namespace Intakt\Gates\Routing;

use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\String\UnicodeString;

final readonly class RouteNamesFollowUseCases
{
    private const string CONTROLLER = '/^Intakt\\\\(?:Core|Plugin)\\\\(\w+)\\\\UseCase\\\\(\w+)\\\\/';

    private OwnControllers $controllers;

    /**
     * @param array<int|string, string> $classOfService
     * @param list<string>              $reflectedClasses
     */
    public function __construct(array $classOfService, array $reflectedClasses)
    {
        $this->controllers = new OwnControllers($classOfService, $reflectedClasses);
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
        $findings = [];

        // Because a route collection keeps its routes in a PHP array, a numeric name such as "123" comes back as an integer key.
        /** @var array<int|string, Route> $named */
        $named = $routes->all();

        foreach ($named as $name => $route) {
            $controller = $this->controllers->classOf($route);
            $finding = null === $controller ? null : $this->findingFor((string) $name, $controller);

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
        return $this->controllers->classesIn($routes);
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
