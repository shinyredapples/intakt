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

    // Because Symfony serves a controller from the class PHP has loaded, which the kernel may load while it boots under any spelling, only the booted console knows the declared one; a declared function it serves without loading a class, so an autoloader throwing for that name is ignored, and functions are read before any class is loaded, since loading one may declare a function that shadows a later route's service.
    private const string REFLECT_AT_SHUTDOWN = <<<'PHP'
        <?php

        register_shutdown_function(static function (): void {
            $declared = ['classes' => [], 'functions' => []];
            $names = json_decode((string) file_get_contents(%s), true, 512, JSON_THROW_ON_ERROR);
            $functions = array_values(array_filter($names, function_exists(...)));
            foreach ($functions as $name) {
                $declared['functions'][] = new ReflectionFunction($name)->getName();
            }
            foreach ($names as $name) {
                try {
                    if (class_exists($name)) {
                        $declared['classes'][] = new ReflectionClass($name)->getName();
                    }
                } catch (Throwable $refused) {
                    if (!in_array($name, $functions, true)) {
                        throw $refused;
                    }
                }
            }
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

        $controllers = new RouteNamesFollowUseCases($classOfService, [], [])->controllerNamesIn($routes);
        $reflected = $this->reflectedNamesOf($workspace, $controllers, $environment);

        if (null === $reflected) {
            return 'the controllers\' classes could not be reflected in the booted console, so their declared spelling cannot be read';
        }

        return new RouteNamesFollowUseCases($classOfService, $reflected['classes'], $reflected['functions'])->findingsIn($routes);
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
     * @return array<int|string, string>|string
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
     * @return array<int|string, string>|null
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
     * @return array<int|string, string>
     */
    private function definedClasses(array $definitions): array
    {
        $classes = [];

        // Because PHP keeps a numeric service ID such as "123" as an integer key, which a lookup by the string "123" still finds, every key is kept whatever its type.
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
     * @return array{classes: list<string>, functions: list<string>}|null
     */
    private function reflectedNamesOf(Workspace $workspace, array $controllers, array $environment): ?array
    {
        if ([] === $controllers) {
            return ['classes' => [], 'functions' => []];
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

        $classes = $this->namesIn($declared, 'classes');
        $functions = $this->namesIn($declared, 'functions');

        return null === $classes || null === $functions ? null : ['classes' => $classes, 'functions' => $functions];
    }

    /**
     * @return list<string>|null
     */
    private function namesIn(mixed $declared, string $kind): ?array
    {
        $names = is_array($declared) ? ($declared[$kind] ?? null) : null;

        if (!is_array($names) || !array_is_list($names)) {
            return null;
        }

        return array_values(array_filter($names, is_string(...)));
    }
}
