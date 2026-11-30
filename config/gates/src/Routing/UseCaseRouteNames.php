<?php

declare(strict_types=1);

namespace Intakt\Gates\Routing;

use Symfony\Component\String\UnicodeString;

final readonly class UseCaseRouteNames
{
    private const string CONTROLLER = '/^Intakt\\\\(?:Core|Plugin)\\\\(\w+)\\\\UseCase\\\\(\w+)\\\\/';

    private const string OWN_NAMESPACE = 'intakt\\';

    // Because PHP class names ignore case, Symfony serves intakt\... just like Intakt\...
    public function isOwn(string $name): bool
    {
        return 0 === strncasecmp($name, self::OWN_NAMESPACE, strlen(self::OWN_NAMESPACE));
    }

    public function findingFor(string $name, string $class): ?string
    {
        $expected = $this->expectedNameOf($class);

        if (null === $expected) {
            return sprintf('Route "%s" is served by %s, which is not in a UseCase/<Name>/ folder directly inside its module (src/Core/<Module>/ or src/Plugin/<Module>/): move the controller into one, so the route name can be <module>_<use_case>.', $name, $class);
        }

        if ($expected === $name) {
            return null;
        }

        return sprintf('Route "%s" is served by %s, so it must be named "%s" (<module>_<use_case>): rename the route, or move the controller into the UseCase/<Name>/ folder the name says.', $name, $class, $expected);
    }

    public function classFindingFor(string $name, string $usedClass, string $declaredClass): ?string
    {
        // Because an alias under Intakt\ could hide a class from anywhere, only a class neither named nor declared under Intakt\ is left to its vendor.
        if (!$this->isOwn($usedClass) && !$this->isOwn($declaredClass)) {
            return null;
        }

        // Because Symfony serves a class alias from the class it points at, a name that differs in more than letter case says nothing about where the controller lives.
        if (0 !== strcasecmp($usedClass, $declaredClass)) {
            return $this->aliasFindingFor($name, $usedClass, $declaredClass);
        }

        return $this->findingFor($name, $declaredClass);
    }

    private function expectedNameOf(string $class): ?string
    {
        if (1 !== preg_match(self::CONTROLLER, $class, $parts)) {
            return null;
        }

        return $this->snake($parts[1]).'_'.$this->snake($parts[2]);
    }

    private function snake(string $word): string
    {
        return new UnicodeString($word)->snake()->toString();
    }

    private function aliasFindingFor(string $name, string $usedClass, string $declaredClass): string
    {
        $expected = $this->expectedNameOf($declaredClass);
        $rename = null === $expected || $expected === $name ? '' : sprintf(', and name the route "%s" (<module>_<use_case>)', $expected);

        return sprintf('Route "%s" is served by %s, an alias of the class %s: name the declared class in the route or its service definition%s.', $name, $usedClass, $declaredClass, $rename);
    }
}
