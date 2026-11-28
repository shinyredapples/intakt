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
     * @param array<array-key, string> $classOfService
     * @param array<array-key, string> $declaredClasses
     */
    public function __construct(private array $classOfService, private array $declaredClasses)
    {
    }

    /**
     * @return list<string>
     */
    public function findingsIn(RouteCollection $routes): array
    {
        $findings = [];

        foreach ($routes as $name => $route) {
            $used = $this->usedClassOf($route);

            if (null !== $used) {
                $findings = [...$findings, ...$this->findingsFor($name, $used)];
            }
        }

        return $findings;
    }

    /**
     * @return list<string>
     */
    public function controllerClassesIn(RouteCollection $routes): array
    {
        $classes = [];

        foreach ($routes as $route) {
            $used = $this->usedClassOf($route);

            if (null !== $used) {
                $classes[$used] = $used;
            }
        }

        return array_values($classes);
    }

    // Because Symfony serves a controller named by its service ID from that service's class.
    private function usedClassOf(Route $route): ?string
    {
        $controller = $this->controllerOf($route);

        return null === $controller ? null : ltrim($this->classOfService[$controller] ?? $controller, '\\');
    }

    private function controllerOf(Route $route): ?string
    {
        $controller = $route->getDefault('_controller');

        // Because a route may also name its controller as [class, method], which serves the route just like Class::method.
        if (is_array($controller) && array_is_list($controller) && 2 === count($controller) && is_string($controller[0])) {
            $controller = $controller[0];
        }

        // Because a route file may write the class with a leading backslash, which names the same class.
        return is_string($controller) ? ltrim(explode('::', $controller)[0], '\\') : null;
    }

    /**
     * @return list<string>
     */
    private function findingsFor(string $name, string $used): array
    {
        $declared = $this->declaredClasses[$used] ?? null;

        // Because a controller the gate cannot resolve could be any class, skipping it would let any route name pass.
        if (null === $declared) {
            return [sprintf('Route "%s" is served by %s, which is no declared class and no service of one: name the controller by a class that exists or by the ID of a service whose class does, so the route name can be checked against <module>_<use_case>.', $name, $used)];
        }

        // Because an Intakt name may alias a class declared elsewhere, only a route that neither names nor declares an Intakt class is another vendor's.
        $declaredOwn = $this->isOwn($declared);

        if (!$declaredOwn && !$this->isOwn($used)) {
            return [];
        }

        return array_values(array_filter([$this->aliasFindingFor($name, $used, $declared), $declaredOwn ? $this->findingFor($name, $declared) : null], is_string(...)));
    }

    // Because PHP class names ignore case, Symfony serves intakt\... just like Intakt\...
    private function isOwn(string $class): bool
    {
        return 0 === strncasecmp($class, self::OWN_NAMESPACE, strlen(self::OWN_NAMESPACE));
    }

    // Because a class_alias name may sit in another folder than the class it names, a name differing in more than letter case hides the use case.
    private function aliasFindingFor(string $name, string $used, string $declared): ?string
    {
        if (0 === strcasecmp($used, $declared)) {
            return null;
        }

        return sprintf('Route "%s" is served by %s, a class alias of %s: name the controller by the class it declares, so the route name follows the folder the class is declared in.', $name, $used, $declared);
    }

    private function findingFor(string $name, string $controller): ?string
    {
        if (1 !== preg_match(self::CONTROLLER, $controller, $parts)) {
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
