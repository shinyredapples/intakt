<?php

declare(strict_types=1);

namespace Intakt\Gates;

use Intakt\Gates\Routing\RouteNamesFollowUseCases;
use JsonException;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

final readonly class BootedConsole
{
    // Because the shipped routes and services are the ones a user reaches; the dev and test environments only add other vendors' tools.
    private const string ENVIRONMENT = 'prod';

    // Because Symfony serves a controller from the class PHP has loaded, which the kernel may load while it boots under any spelling, only the booted console knows the declared one; functions are read before any class is loaded, since loading one may declare a function that shadows a later route's service.
    private const string REFLECT_AT_SHUTDOWN = <<<'PHP'
        <?php

        register_shutdown_function(static function (): void {
            $declared = ['classes' => [], 'functions' => []];
            $names = json_decode((string) file_get_contents(%s), true, 512, JSON_THROW_ON_ERROR);
            foreach (array_filter($names, function_exists(...)) as $name) {
                $declared['functions'][] = new ReflectionFunction($name)->getName();
            }
            foreach (array_filter($names, class_exists(...)) as $name) {
                $declared['classes'][] = new ReflectionClass($name)->getName();
            }
            file_put_contents(%s, json_encode($declared, JSON_THROW_ON_ERROR));
        });

        PHP;

    private const string NO_ROUTE_LIST = 'debug:router printed no route list in JSON, so the routes cannot be read';

    private const array OPTIONS = ['--format=json', '--env='.self::ENVIRONMENT, '--no-ansi', '--no-interaction'];

    public function __construct(private Workspace $workspace, private ScratchDirectory $cache)
    {
    }

    public function routes(): RouteCollection|string
    {
        $result = $this->ran(['debug:router']);

        if (is_string($result)) {
            return $result;
        }

        $listed = $this->decoded($result->output);

        if (!is_array($listed)) {
            return $this->unreadable(self::NO_ROUTE_LIST, $result);
        }

        // Because Symfony prints a router whose names are 0, 1, ... as a JSON list, a list is read like an object keyed 0, 1, ..., and the rule refuses those numeric names.
        return $this->routesFrom($listed) ?? self::NO_ROUTE_LIST;
    }

    /**
     * @return array<mixed>|string
     */
    public function parameters(): array|string
    {
        return $this->listing(['debug:container', '--parameters'], 'parameter list', 'the parameters');
    }

    /**
     * @return list<array<mixed>>|string
     */
    public function containerListing(): array|string
    {
        $listings = [];

        // Because Symfony serves a route from a hidden service (an ID starting with a dot) too, and --show-hidden lists only those.
        foreach ([['debug:container'], ['debug:container', '--show-hidden']] as $arguments) {
            $listed = $this->listing($arguments, 'service list', 'the services');

            if (is_string($listed)) {
                return $listed;
            }

            $listings[] = $listed;
        }

        return $listings;
    }

    /**
     * @return array<int|string, string>|string
     */
    public function classOfService(): array|string
    {
        // Because a route may name its controller by service ID, the services' classes say which class serves it.
        $listings = $this->containerListing();

        if (is_string($listings)) {
            return $listings;
        }

        return RouteNamesFollowUseCases::classOfServiceFrom(...$listings)
            ?? 'debug:container printed no service list in JSON, so controllers named by service ID cannot be read';
    }

    /**
     * @param list<string> $names
     *
     * @return array{classes: list<string>, functions: list<string>}|null
     */
    public function reflectedNamesOf(array $names): ?array
    {
        if ([] === $names) {
            return ['classes' => [], 'functions' => []];
        }

        $declared = $this->answerAtShutdown(self::REFLECT_AT_SHUTDOWN, $names);

        if (is_string($declared)) {
            return null;
        }

        $classes = $this->namesIn($declared, 'classes');
        $functions = $this->namesIn($declared, 'functions');

        return null === $classes || null === $functions ? null : ['classes' => $classes, 'functions' => $functions];
    }

    /**
     * @param list<string> $names
     *
     * @return array<mixed>|string
     */
    public function answerAtShutdown(string $hook, array $names): array|string
    {
        $scratch = ScratchDirectory::create('intakt-route-classes');

        if (!$scratch instanceof ScratchDirectory) {
            return 'no temporary directory could be created for the answer of the booted console';
        }

        try {
            // Because many class names exceed what one command line argument may hold, they go through a file, and the answer goes to a file so nothing the console prints can mix into it.
            $list = $scratch->path.'/classes.json';
            $answer = $scratch->path.'/answer.json';
            $hookFile = $scratch->path.'/hook.php';
            file_put_contents($list, json_encode($names, JSON_THROW_ON_ERROR));
            // Because a hook that builds what the kernel builds, such as attribute routes, must build it for the environment the console boots in, it gets that environment third.
            file_put_contents($hookFile, sprintf($hook, var_export($list, true), var_export($answer, true), var_export(self::ENVIRONMENT, true)));
            $booted = $this->workspace->command([PHP_BINARY, '-d', 'auto_prepend_file='.$hookFile, $this->workspace->root.'/bin/console', 'debug:router', ...self::OPTIONS], $this->environment());

            if (!$booted->succeeded()) {
                return 'debug:router exited with '.$booted->exitCode.': '.$booted->firstErrorLine();
            }

            $decoded = is_file($answer) ? $this->decoded((string) file_get_contents($answer)) : null;

            return is_array($decoded) ? $decoded : $this->unreadable('the booted console wrote no answer in JSON', $booted);
        } finally {
            $scratch->discard();
        }
    }

    /**
     * @param list<string> $arguments
     */
    private function ran(array $arguments): ProcessResult|string
    {
        $result = $this->workspace->command([PHP_BINARY, $this->workspace->root.'/bin/console', ...$arguments, ...self::OPTIONS], $this->environment());

        return $result->succeeded() ? $result : $arguments[0].' exited with '.$result->exitCode.': '.$result->firstErrorLine();
    }

    /**
     * @return array<string, string|false>
     */
    private function environment(): array
    {
        // Because a warmed prod container is never compiled again, it can hold routes the tree no longer has; each run builds the kernel in a cache of its own.
        return ['APP_CACHE_DIR' => $this->cache->path, 'APP_BUILD_DIR' => $this->cache->path, 'APP_DEBUG' => false, 'SHELL_VERBOSITY' => false];
    }

    private function decoded(string $json): mixed
    {
        try {
            return json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }
    }

    private function unreadable(string $failure, ProcessResult $result): string
    {
        $line = $result->firstErrorLine();

        // Because the first error line falls back to the output, valid JSON in the wrong shape would be reported as its own error line.
        return '' === $line || json_validate($result->output) ? $failure : $failure.': '.$line;
    }

    /**
     * @param array<mixed> $listed
     */
    private function routesFrom(array $listed): ?RouteCollection
    {
        $routes = new RouteCollection();

        // Because JSON decoding turns a numeric route name such as "123" into an integer key, which still names a route.
        foreach ($listed as $name => $route) {
            if (!is_array($route) || !is_string($route['path'] ?? null) || !is_array($route['defaults'] ?? null)) {
                return null;
            }

            $routes->add((string) $name, new Route($route['path'], $route['defaults']));
        }

        return $routes;
    }

    /**
     * @param list<string> $arguments
     *
     * @return array<mixed>|string
     */
    private function listing(array $arguments, string $listed, string $subject): array|string
    {
        $result = $this->ran($arguments);

        if (is_string($result)) {
            return $result;
        }

        $decoded = $this->decoded($result->output);

        return is_array($decoded) ? $decoded : $this->unreadable(sprintf('%s printed no %s in JSON, so %s cannot be read', $arguments[0], $listed, $subject), $result);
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
