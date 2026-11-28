<?php

declare(strict_types=1);

namespace Intakt\Gates;

use Intakt\Gates\Routing\RouteNamesFollowUseCases;
use JsonException;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

final class RouteNamesGate implements RunsTheChangesCode
{
    // Because the shipped routes are the ones a user reaches; the dev and test environments only add other vendors' tools.
    private const string ENVIRONMENT = 'prod';

    // Because Symfony serves a controller from the class PHP has loaded, which the kernel may load while it boots under any spelling, only the booted console knows the declared one.
    private const string REFLECT_AT_SHUTDOWN = <<<'PHP'
        <?php

        register_shutdown_function(static function (): void {
            $declared = [];
            $classes = json_decode((string) file_get_contents(%s), true, 512, JSON_THROW_ON_ERROR);
            // Because an autoloader may load a class only under its declared spelling, every name is loaded before any is judged, so the order of the routes cannot decide which spellings resolve.
            foreach ($classes as $class) {
                class_exists($class);
            }
            foreach ($classes as $class) {
                if (class_exists($class, false)) {
                    $declared[] = [$class, new ReflectionClass($class)->getName()];
                }
            }
            // Because JSON object keys such as "123" decode as integers, the answer is a list of [used, declared] pairs, which keeps a numeric class alias a string.
            file_put_contents(%s, json_encode($declared, JSON_THROW_ON_ERROR));
        });

        PHP;

    private const array OPTIONS = ['--format=json', '--env='.self::ENVIRONMENT, '--no-ansi', '--no-interaction'];

    public function name(): string
    {
        return 'routes';
    }

    public function run(Workspace $workspace): GateResult
    {
        if (!is_file($workspace->root.'/bin/console')) {
            return GateResult::failedBecause($this->name(), 'bin/console not found, so the routes cannot be read');
        }

        $cache = ScratchDirectory::create('intakt-routes');

        if (!$cache instanceof ScratchDirectory) {
            return GateResult::failedBecause($this->name(), 'no temporary cache directory could be created, so the routes cannot be read');
        }

        try {
            $outcome = $this->outcomeIn($workspace, $cache);
        } finally {
            $cache->discard();
        }

        return is_string($outcome) ? GateResult::failedBecause($this->name(), $outcome) : GateResult::withFindings($this->name(), $outcome);
    }

    /**
     * @return list<string>|string
     */
    private function outcomeIn(Workspace $workspace, ScratchDirectory $cache): array|string
    {
        $console = $workspace->root.'/bin/console';
        // Because a warmed prod container is never compiled again, it can hold routes the tree no longer has; each run builds the kernel in a cache of its own.
        $environment = ['APP_CACHE_DIR' => $cache->path, 'APP_BUILD_DIR' => $cache->path, 'APP_DEBUG' => false, 'SHELL_VERBOSITY' => false];

        $listing = $workspace->command([PHP_BINARY, $console, 'debug:router', ...self::OPTIONS], $environment);

        if (!$listing->succeeded()) {
            return 'debug:router exited with '.$listing->exitCode.': '.$listing->firstErrorLine();
        }

        $routes = $this->routesFrom($listing->output);

        if (!$routes instanceof RouteCollection) {
            return 'debug:router printed no route list in JSON, so the routes cannot be read';
        }

        $classOfService = $this->classOfServiceIn($workspace, $console, $environment);

        if (is_string($classOfService)) {
            return $classOfService;
        }

        $controllers = new RouteNamesFollowUseCases($classOfService, declaredClasses: [])->controllerClassesIn($routes);
        $declaredClasses = $this->declaredClassesOf($workspace, $controllers, $environment);

        if (null === $declaredClasses) {
            return 'the controllers\' classes could not be reflected in the booted console, so their declared names cannot be read';
        }

        return new RouteNamesFollowUseCases($classOfService, $declaredClasses)->findingsIn($routes);
    }

    private function routesFrom(string $json): ?RouteCollection
    {
        $listed = $this->decoded($json);

        if (!is_array($listed)) {
            return null;
        }

        $routes = new RouteCollection();

        foreach ($listed as $name => $route) {
            if (!is_string($name) || !is_array($route) || !is_string($route['path'] ?? null) || !is_array($route['defaults'] ?? null)) {
                return null;
            }

            $routes->add($name, new Route($route['path'], $route['defaults']));
        }

        return $routes;
    }

    private function decoded(string $json): mixed
    {
        try {
            return json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }
    }

    /**
     * @param array<string, string|false> $environment
     *
     * @return array<array-key, string>|string
     */
    private function classOfServiceIn(Workspace $workspace, string $console, array $environment): array|string
    {
        $listings = [
            // Because a route may name its controller by service ID, the services' classes say which use case serves it.
            $workspace->command([PHP_BINARY, $console, 'debug:container', ...self::OPTIONS], $environment),
            // Because Symfony serves a route from a hidden service (an ID starting with a dot) too, and --show-hidden lists only those.
            $workspace->command([PHP_BINARY, $console, 'debug:container', '--show-hidden', ...self::OPTIONS], $environment),
        ];

        foreach ($listings as $listed) {
            if (!$listed->succeeded()) {
                return 'debug:container exited with '.$listed->exitCode.': '.$listed->firstErrorLine();
            }
        }

        return $this->classOfServiceFrom(...array_map(static fn (ProcessResult $listed): string => $listed->output, $listings))
            ?? 'debug:container printed no service list in JSON, so controllers named by service ID cannot be read';
    }

    /**
     * @return array<array-key, string>|null
     */
    private function classOfServiceFrom(string ...$listings): ?array
    {
        $definitions = [];
        $aliases = [];

        foreach ($listings as $json) {
            $listed = $this->decoded($json);

            if (!is_array($listed) || !is_array($listed['definitions'] ?? null) || !is_array($listed['aliases'] ?? [])) {
                return null;
            }

            $definitions += $listed['definitions'];
            $aliases += $listed['aliases'] ?? [];
        }

        // Because a visible alias may point at a hidden definition and the other way round, both listings are joined before aliases are resolved.
        $classes = $this->definedClasses($definitions);

        return $classes + $this->aliasedClasses($aliases, $classes);
    }

    /**
     * @param array<mixed> $definitions
     *
     * @return array<array-key, string>
     */
    private function definedClasses(array $definitions): array
    {
        $classes = [];

        // Because PHP decodes a numeric JSON key such as "123" as an integer, which still names the service "123" a route may be served through.
        foreach ($definitions as $id => $definition) {
            if (is_array($definition) && is_string($definition['class'] ?? null)) {
                $classes[$id] = $definition['class'];
            }
        }

        return $classes;
    }

    /**
     * @param array<mixed>             $aliases
     * @param array<array-key, string> $classes
     *
     * @return array<array-key, string>
     */
    private function aliasedClasses(array $aliases, array $classes): array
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

    /**
     * @param list<string>                $controllers
     * @param array<string, string|false> $environment
     *
     * @return array<array-key, string>|null
     */
    private function declaredClassesOf(Workspace $workspace, array $controllers, array $environment): ?array
    {
        if ([] === $controllers) {
            return [];
        }

        $scratch = ScratchDirectory::create('intakt-route-classes');

        if (!$scratch instanceof ScratchDirectory) {
            return null;
        }

        try {
            // Because many class names exceed what one command line argument may hold, they go through a file, and the answer goes to a file so nothing the console prints can mix into it.
            $list = $scratch->path.'/classes.json';
            $answer = $scratch->path.'/declared.json';
            $hook = $scratch->path.'/reflect.php';
            file_put_contents($list, json_encode($controllers, JSON_THROW_ON_ERROR));
            file_put_contents($hook, sprintf(self::REFLECT_AT_SHUTDOWN, var_export($list, true), var_export($answer, true)));
            $booted = $workspace->command([PHP_BINARY, '-d', 'auto_prepend_file='.$hook, $workspace->root.'/bin/console', 'debug:router', ...self::OPTIONS], $environment);
            $declared = $booted->succeeded() && is_file($answer) ? $this->decoded((string) file_get_contents($answer)) : null;
        } finally {
            $scratch->discard();
        }

        return is_array($declared) ? $this->declaredClassOfUsedName($declared) : null;
    }

    /**
     * @param array<mixed> $pairs
     *
     * @return array<array-key, string>|null
     */
    private function declaredClassOfUsedName(array $pairs): ?array
    {
        $declared = [];

        // Because a class the console did not report stays out of the map, the rule refuses its route instead of guessing its name.
        foreach ($pairs as $pair) {
            if (!is_array($pair) || !array_is_list($pair) || 2 !== count($pair) || !is_string($pair[0]) || !is_string($pair[1])) {
                return null;
            }

            $declared[$pair[0]] = $pair[1];
        }

        return $declared;
    }
}
