<?php

declare(strict_types=1);

namespace Intakt\Gates;

use JsonException;
use stdClass;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

final readonly class BootedConsole
{
    // Because the shipped routes and services are the ones a user reaches; the dev and test environments only add other vendors' tools.
    private const string ENVIRONMENT = 'prod';

    // Because Symfony serves a controller from the class PHP has loaded, which the kernel may load while it boots under any spelling, only the booted console knows the declared one; functions are read before any class is loaded, since loading one may declare a function that shadows a later route's service; classes are read only after every name was autoloaded, since loading a later route's class may declare an earlier route's under another spelling.
    private const string REFLECT_AT_SHUTDOWN = <<<'PHP'
        <?php

        register_shutdown_function(static function (): void {
            $declared = ['classes' => [], 'functions' => []];
            $names = json_decode((string) file_get_contents(%s), true, 512, JSON_THROW_ON_ERROR);
            foreach (array_filter($names, function_exists(...)) as $name) {
                $declared['functions'][] = new ReflectionFunction($name)->getName();
            }
            array_map(class_exists(...), $names);
            foreach (array_filter($names, static fn (string $name): bool => class_exists($name, false)) as $name) {
                $declared['classes'][] = [$name, new ReflectionClass($name)->getName()];
            }
            file_put_contents(%s, json_encode($declared, JSON_THROW_ON_ERROR));
        });

        PHP;

    private const string NO_ROUTE_LIST = 'debug:router printed no route list in JSON, so the routes cannot be read';

    private const string NO_COMMAND_LIST = 'debug:container printed no command definitions with a class and tags each, so the commands cannot be read';

    // Because Symfony's console heads a thrown error with the file and line it came from, a line of only that shape names where the boot failed and holds nothing the change's code wrote.
    private const string ERROR_LOCATION = '/^In (?:[\w.-]+|n\/a) line (?:\d+|n\/a):$/';

    private const array OPTIONS = ['--format=json', '--env='.self::ENVIRONMENT, '--no-ansi', '--no-interaction'];

    public function __construct(private Workspace $workspace, private ScratchDirectory $cache, private ConsoleErrors $errors = ConsoleErrors::Repeated)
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
     * @return array<array-key, array{class: string, tags: array<mixed>}>|string
     */
    public function commands(): array|string
    {
        $definitions = [];

        // Because Symfony registers a command from a hidden service (an ID starting with a dot) too, and --show-hidden lists only those.
        foreach ([[], ['--show-hidden']] as $hidden) {
            $listed = $this->listing(['debug:container', '--tag=console.command', ...$hidden], 'command list', 'the commands');

            if (is_string($listed)) {
                return $listed;
            }

            $read = $this->commandDefinitionsIn($listed);

            if (null === $read) {
                return self::NO_COMMAND_LIST;
            }

            $definitions += $read;
        }

        return $definitions;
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
     * @param list<string> $names
     *
     * @return array{classes: array<array-key, string>, functions: list<string>}|null
     */
    public function reflectedNamesOf(array $names): ?array
    {
        if ([] === $names) {
            return ['classes' => [], 'functions' => []];
        }

        $answer = $this->answerAtShutdown(self::REFLECT_AT_SHUTDOWN, $names);
        $declared = is_string($answer) ? null : $answer;
        $classes = $this->declaredClassesIn($declared);
        $functions = $this->namesIn($declared, 'functions');

        return null === $classes || null === $functions ? null : ['classes' => $classes, 'functions' => $functions];
    }

    /**
     * @param list<string> $names
     * @param list<string> $arguments
     */
    public function answerAtShutdown(string $hook, array $names, array $arguments = []): stdClass|string
    {
        $scratch = ScratchDirectory::create('intakt-route-classes');

        if (!$scratch instanceof ScratchDirectory) {
            return 'no temporary directory could be created for the answer of the booted console';
        }

        try {
            // Because many class names exceed what one command line argument may hold, they go through a file, and the answer goes to a file so nothing the console prints can mix into it.
            $list = $scratch->path.'/classes.json';
            $answer = $scratch->path.'/declared.json';
            $hookFile = $scratch->path.'/hook.php';
            file_put_contents($list, json_encode($names, JSON_THROW_ON_ERROR));
            // Because a hook that builds what the kernel builds, such as attribute routes, must build it for the environment the console boots in, it gets that environment third.
            file_put_contents($hookFile, sprintf($hook, var_export($list, true), var_export($answer, true), var_export(self::ENVIRONMENT, true)));
            $booted = $this->workspace->command([PHP_BINARY, '-d', 'auto_prepend_file='.$hookFile, $this->workspace->root.'/bin/console', 'debug:router', ...$arguments, ...self::OPTIONS], $this->environment());

            // Because the hook loads the change's code, which may write a configuration value to the error output, nothing the console prints in this run is repeated.
            if (!$booted->succeeded()) {
                return 'debug:router exited with '.$booted->exitCode;
            }

            $read = is_file($answer) ? $this->answerFrom((string) file_get_contents($answer)) : null;

            return $read ?? 'the booted console wrote no answer in JSON';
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

        if ($result->succeeded()) {
            return $result;
        }

        $failure = $arguments[0].' exited with '.$result->exitCode;
        $line = $this->errorLineOf($result);

        return ConsoleErrors::Repeated === $this->errors || '' !== $line ? $failure.': '.$line : $failure;
    }

    private function errorLineOf(ProcessResult $result): string
    {
        $line = $result->firstErrorLine();

        return ConsoleErrors::Repeated === $this->errors || 1 === preg_match(self::ERROR_LOCATION, $line) ? $line : '';
    }

    /**
     * @param array<mixed> $listed
     *
     * @return array<array-key, array{class: string, tags: array<mixed>}>|null
     */
    private function commandDefinitionsIn(array $listed): ?array
    {
        $definitions = $listed['definitions'] ?? null;

        if (!is_array($definitions)) {
            return null;
        }

        $read = [];

        foreach ($definitions as $id => $definition) {
            if (!is_array($definition) || !is_string($definition['class'] ?? null) || '' === $definition['class'] || !is_array($definition['tags'] ?? null)) {
                return null;
            }

            $read[$id] = ['class' => $definition['class'], 'tags' => $definition['tags']];
        }

        return $read;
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
        $line = $this->errorLineOf($result);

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

    // Because decoding JSON objects as arrays turns {"0": a, "1": b} into the list [a, b], the answer keeps its objects, so only a JSON array counts as a pair.
    private function answerFrom(string $json): ?stdClass
    {
        try {
            $answer = json_decode($json, false, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        return $answer instanceof stdClass ? $answer : null;
    }

    /**
     * @return array<array-key, string>|null
     */
    private function declaredClassesIn(?stdClass $declared): ?array
    {
        $pairs = $declared->classes ?? null;

        if (!is_array($pairs) || !array_is_list($pairs)) {
            return null;
        }

        $classes = [];

        // Because the hook sends [used name, declared name] pairs, a numeric class alias such as "123" never becomes a JSON object key; PHP still keys it as an integer here, and RouteNamesFollowUseCases casts it back.
        foreach ($pairs as $pair) {
            if (!is_array($pair) || !array_is_list($pair) || 2 !== count($pair) || !is_string($pair[0]) || !is_string($pair[1])) {
                return null;
            }

            $classes[$pair[0]] = $pair[1];
        }

        return $classes;
    }

    /**
     * @return list<string>|null
     */
    private function namesIn(?stdClass $declared, string $kind): ?array
    {
        $names = $declared->{$kind} ?? null;

        if (!is_array($names) || !array_is_list($names)) {
            return null;
        }

        return array_values(array_filter($names, is_string(...)));
    }
}
