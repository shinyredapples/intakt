<?php

declare(strict_types=1);

namespace Intakt\Gates;

use Intakt\Gates\Registration\CommandsDeclaredByAttributes;
use Intakt\Gates\Registration\RoutesDeclaredByAttributes;
use Intakt\Gates\Routing\OwnControllers;

final class RegistrationGate implements RunsTheChangesCode
{
    // Because Symfony's own attribute loader combines a class's #[Route] prefix with its methods' routes, it answers which names and paths the attributes declare; #[AsCommand] joins a name and its aliases with "|".
    private const string READ_ATTRIBUTES = <<<'PHP'
        static function (array $question): array {
            $loader = new Symfony\Component\Routing\Loader\AttributeRouteControllerLoader($question['environment']);
            $routes = [];
            foreach ($question['controllers'] as $class) {
                $routes[$class] = [];
                if (class_exists($class) && !new ReflectionClass($class)->isAbstract()) {
                    foreach ($loader->load($class) as $name => $route) {
                        $routes[$class][] = [$name, $route->getPath()];
                    }
                }
            }
            $commands = [];
            foreach ($question['commands'] as $class) {
                $commands[$class] = [];
                foreach (class_exists($class) ? new ReflectionClass($class)->getAttributes(Symfony\Component\Console\Attribute\AsCommand::class) : [] as $attribute) {
                    $commands[$class] = array_values(array_filter(explode('|', $attribute->newInstance()->name), strlen(...)));
                }
            }

            return ['routes' => $routes, 'commands' => $commands];
        }
        PHP;

    public function name(): string
    {
        return 'registration';
    }

    public function run(Workspace $workspace): GateResult
    {
        $outcome = BootedConsole::read($workspace, 'the routes and commands', $this->outcomeIn(...));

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

        $tagged = $console->definitionsTagged(CommandsDeclaredByAttributes::TAG);

        if (is_string($tagged)) {
            return $tagged;
        }

        $controllers = new OwnControllers($classOfService);
        $commands = new CommandsDeclaredByAttributes($tagged);
        $answer = $console->answer(self::READ_ATTRIBUTES, ['environment' => BootedConsole::ENVIRONMENT, 'controllers' => $controllers->classesIn($routes), 'commands' => $commands->ownClasses()]);
        $declaredRoutes = is_array($answer) ? $this->declaredRoutesIn($answer['routes'] ?? null) : null;
        $declaredCommands = is_array($answer) ? $this->declaredCommandsIn($answer['commands'] ?? null) : null;

        if (null === $declaredRoutes || null === $declaredCommands) {
            return 'the attributes of the controllers and commands could not be read in the booted console, so their registration cannot be judged';
        }

        return [...new RoutesDeclaredByAttributes($controllers, $declaredRoutes)->findingsIn($routes), ...$commands->findingsWith($declaredCommands)];
    }

    /**
     * @return array<string, list<array{string, string}>>|null
     */
    private function declaredRoutesIn(mixed $answer): ?array
    {
        if (!is_array($answer)) {
            return null;
        }

        $declared = [];

        foreach ($answer as $class => $routes) {
            $routes = is_string($class) ? $this->namesAndPathsIn($routes) : null;

            if (null === $routes) {
                return null;
            }

            $declared[$class] = $routes;
        }

        return $declared;
    }

    /**
     * @return list<array{string, string}>|null
     */
    private function namesAndPathsIn(mixed $routes): ?array
    {
        if (!is_array($routes) || !array_is_list($routes)) {
            return null;
        }

        $namesAndPaths = [];

        foreach ($routes as $route) {
            if (!is_array($route) || !is_string($route[0] ?? null) || !is_string($route[1] ?? null)) {
                return null;
            }

            $namesAndPaths[] = [$route[0], $route[1]];
        }

        return $namesAndPaths;
    }

    /**
     * @return array<string, list<string>>|null
     */
    private function declaredCommandsIn(mixed $answer): ?array
    {
        if (!is_array($answer)) {
            return null;
        }

        $declared = [];

        foreach ($answer as $class => $names) {
            if (!is_string($class) || !is_array($names) || !array_is_list($names) || $names !== array_filter($names, is_string(...))) {
                return null;
            }

            $declared[$class] = $names;
        }

        return $declared;
    }
}
