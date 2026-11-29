<?php

declare(strict_types=1);

namespace Intakt\Gates;

use Intakt\Gates\Routing\RouteNamesFollowUseCases;

final class RouteNamesGate implements RunsTheChangesCode
{
    // Because Symfony serves a controller from the class PHP has loaded, which the kernel may load while it boots under any spelling, only the booted console knows the declared one.
    private const string REFLECT_DECLARED_NAMES = <<<'PHP'
        static function (array $classes): array {
            $declared = [];
            foreach ($classes as $class) {
                if (class_exists($class)) {
                    $declared[] = new ReflectionClass($class)->getName();
                }
            }

            return $declared;
        }
        PHP;

    public function name(): string
    {
        return 'routes';
    }

    public function run(Workspace $workspace): GateResult
    {
        $outcome = BootedConsole::read($workspace, 'the routes', $this->outcomeIn(...));

        return is_string($outcome) ? GateResult::failedBecause($this->name(), $outcome) : GateResult::withFindings($this->name(), $outcome);
    }

    /**
     * @return list<string>|string
     */
    private function outcomeIn(BootedConsole $console): array|string
    {
        $routes = $console->routes();

        if (is_string($routes)) {
            return $routes;
        }

        $classOfService = $console->classOfService();

        if (is_string($classOfService)) {
            return $classOfService;
        }

        $controllers = new RouteNamesFollowUseCases($classOfService, [])->ownControllerClassesIn($routes);
        $reflectedClasses = [] === $controllers ? [] : $this->reflectedClassesOf($console, $controllers);

        if (null === $reflectedClasses) {
            return 'the controllers\' classes could not be reflected in the booted console, so their declared spelling cannot be read';
        }

        return new RouteNamesFollowUseCases($classOfService, $reflectedClasses)->findingsIn($routes);
    }

    /**
     * @param list<string> $controllers
     *
     * @return list<string>|null
     */
    private function reflectedClassesOf(BootedConsole $console, array $controllers): ?array
    {
        $declared = $console->answer(self::REFLECT_DECLARED_NAMES, $controllers);

        if (!is_array($declared) || !array_is_list($declared)) {
            return null;
        }

        return array_values(array_filter($declared, is_string(...)));
    }
}
