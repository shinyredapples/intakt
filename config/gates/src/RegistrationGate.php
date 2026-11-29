<?php

declare(strict_types=1);

namespace Intakt\Gates;

use Intakt\Gates\Routing\RoutesUseTheirAttributes;

final class RegistrationGate implements RunsTheChangesCode
{
    // Because only the booted console resolves every import, environment and closure of the config, the attributes are read there with Symfony's own loader, for the environment the routes were listed in; Symfony calls a controller name that is a function before it looks up a service of that ID, so functions are read first, before loading a class may declare one; a class alias may name an application class under any namespace, so each name is answered with the class it reflects to, and only application classes have their attributes read; a numeric route name reaches the loop as an integer key, so it is cast back to the string it is.
    private const string READ_ATTRIBUTES = <<<'PHP'
        <?php

        register_shutdown_function(static function (): void {
            $names = json_decode((string) file_get_contents(%1$s), true, 512, JSON_THROW_ON_ERROR);
            $read = ['functions' => array_values(array_filter($names, function_exists(...))), 'routes' => []];
            $loader = new Symfony\Component\Routing\Loader\AttributeRouteControllerLoader(%3$s);
            foreach (array_filter($names, class_exists(...)) as $spelled) {
                $class = new ReflectionClass($spelled)->getName();
                $routes = [];
                if (0 === strncasecmp($class, 'Intakt\\', 7)) {
                    foreach ($loader->load($class)->all() as $name => $route) {
                        $routes[] = ['name' => (string) $name, 'path' => $route->getPath(), 'controller' => $route->getDefault('_controller')];
                    }
                }
                $read['routes'][$spelled] = ['class' => $class, 'routes' => $routes];
            }
            file_put_contents(%2$s, json_encode($read, JSON_THROW_ON_ERROR));
        });

        PHP;

    // Because Symfony serves a route named by service ID with the object the container builds, only building that service in the booted kernel tells which class a factory returns; the kernel class comes first in the list, then the service IDs; the console has printed its route list by then, so an error while building is written to the error output and fails the console with it, and the gate fails closed.
    private const string BUILD_SERVICES = <<<'PHP'
        <?php

        register_shutdown_function(static function (): void {
            $ids = json_decode((string) file_get_contents(%1$s), true, 512, JSON_THROW_ON_ERROR);
            $kernelClass = array_shift($ids);
            $kernel = new $kernelClass(%3$s, false);
            $kernel->boot();
            $container = $kernel->getContainer();
            $served = [];
            foreach (array_filter($ids, $container->has(...)) as $id) {
                try {
                    $served[$id] = get_class($container->get($id));
                } catch (Throwable $error) {
                    fwrite(STDERR, 'service '.$id.' cannot be built: '.$error->getMessage()."\n");
                    exit(1);
                }
            }
            file_put_contents(%2$s, json_encode($served, JSON_THROW_ON_ERROR | JSON_FORCE_OBJECT));
        });

        PHP;

    private const string UNREADABLE = 'the #[Route] attributes of the controllers could not be read in the booted console, so routes registered in config cannot be told from attribute routes: ';

    public function name(): string
    {
        return 'registration';
    }

    public function run(Workspace $workspace): GateResult
    {
        if (!is_file($workspace->root.'/bin/console')) {
            return GateResult::failedBecause($this->name(), 'bin/console not found, so the routes cannot be read');
        }

        $cache = ScratchDirectory::create('intakt-registration');

        if (!$cache instanceof ScratchDirectory) {
            return GateResult::failedBecause($this->name(), 'no temporary cache directory could be created, so the routes cannot be read');
        }

        try {
            $outcome = $this->outcomeIn(new BootedConsole($workspace, $cache));
        } finally {
            $cache->discard();
        }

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

        $listed = $console->classOfService();

        if (is_string($listed)) {
            return $listed;
        }

        $read = $this->attributeRoutesOf(new RoutesUseTheirAttributes($listed, [], [])->namesToReadIn($routes), $console);

        if (is_string($read)) {
            return self::UNREADABLE.$read;
        }

        // Because Symfony calls a function before it looks up a service of the same ID, a service is built only for a route that names no function, so a factory Symfony never calls cannot fail the gate.
        $ids = new RoutesUseTheirAttributes($listed, [], $read['functions'])->servicesToBuildIn($routes);
        $classOfService = $this->servedClassesOf($ids, $listed, $console);

        if (is_string($classOfService)) {
            return 'the controller services that routes name could not be built in the booted console, so the class each serves cannot be told: '.$classOfService;
        }

        if ([] !== $ids) {
            $read = $this->attributeRoutesOf(new RoutesUseTheirAttributes($classOfService, [], $read['functions'])->namesToReadIn($routes), $console);
        }

        if (is_string($read)) {
            return self::UNREADABLE.$read;
        }

        return new RoutesUseTheirAttributes($classOfService, $read['routes'], $read['functions'])->findingsIn($routes);
    }

    /**
     * @param list<string>              $ids
     * @param array<int|string, string> $listed
     *
     * @return array<int|string, string>|string
     */
    private function servedClassesOf(array $ids, array $listed, BootedConsole $console): array|string
    {
        if ([] === $ids) {
            return $listed;
        }

        $kernel = $listed['kernel'] ?? null;

        if (null === $kernel) {
            return 'the service list names no kernel class';
        }

        $answer = $console->answerAtShutdown(self::BUILD_SERVICES, [$kernel, ...$ids]);

        if (is_string($answer)) {
            return $answer;
        }

        $served = array_filter($answer, is_string(...));

        return $served === $answer ? $served + $listed : 'the answer holds no class for each service';
    }

    /**
     * @param list<string> $names
     *
     * @return array{routes: array<mixed>, functions: list<string>}|string
     */
    private function attributeRoutesOf(array $names, BootedConsole $console): array|string
    {
        if ([] === $names) {
            return ['routes' => [], 'functions' => []];
        }

        $answer = $console->answerAtShutdown(self::READ_ATTRIBUTES, $names);

        if (is_string($answer)) {
            return $answer;
        }

        $answered = $answer['functions'] ?? null;
        $functions = is_array($answered) ? array_values(array_filter($answered, is_string(...))) : null;

        if (null === $functions || $functions !== $answered) {
            return 'the answer holds no list of functions';
        }

        return is_array($answer['routes'] ?? null) ? ['routes' => $answer['routes'], 'functions' => $functions] : 'the answer holds no routes';
    }
}
