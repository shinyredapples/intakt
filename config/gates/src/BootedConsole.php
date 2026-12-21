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
    private const string ANY_HOST = 'ANY';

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

    // Because PHP may be set to show no error, and anything the console prints may come from the change's code, the hooked run records PHP's last fatal error itself, only a type PHP raises and no script can trigger. A fatal error in the hook's shutdown function skips every later shutdown function, so the record is taken where PHP flushes the output buffers, which it still does after that error.
    private const string RECORD_FATAL_ERROR = <<<'PHP'
        <?php

        ob_start(static function (string $buffer, int $phase): string {
            $error = error_get_last();
            if (0 !== ($phase & PHP_OUTPUT_HANDLER_FINAL) && null !== $error && in_array($error['type'], [E_ERROR, E_COMPILE_ERROR, E_CORE_ERROR], true)) {
                file_put_contents(%s, $error['message']);
            }

            return $buffer;
        });

        require %s;

        PHP;

    private const string NO_ROUTE_LIST = 'debug:router printed no route list in JSON, so the routes cannot be read';

    private const string NO_LISTED_ROUTES = 'the booted console answered no route list in JSON, so the routes cannot be read';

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

        // Because Symfony prints a router whose names are 0, 1, ... as a JSON list, a list is read like an object keyed 0, 1, ..., and the rule refuses those numeric names; a listing in the wrong shape is valid JSON, so it is named without an error line.
        return $this->routesFrom($this->decoded($result->output)) ?? $this->unreadable(self::NO_ROUTE_LIST, $result);
    }

    // Because a hook that lists the routes the router serves sends that listing as a JSON text of its own, it is read here like the output of debug:router.
    public function listedRoutesIn(string $listing): RouteCollection|string
    {
        return $this->routesFrom($this->decoded($listing)) ?? self::NO_LISTED_ROUTES;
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
    public function commandListings(): array|string
    {
        return $this->withHidden(['debug:container', '--tag=console.command'], 'command list', 'the commands');
    }

    /**
     * @return list<array<mixed>>|string
     */
    public function containerListing(): array|string
    {
        return $this->withHidden(['debug:container'], 'service list', 'the services');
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
            $fatal = $scratch->path.'/fatal.txt';
            file_put_contents($fatal, '');
            $recorderFile = $scratch->path.'/recorder.php';
            file_put_contents($recorderFile, sprintf(self::RECORD_FATAL_ERROR, var_export($fatal, true), var_export($hookFile, true)));
            $booted = $this->workspace->command([PHP_BINARY, '-d', 'auto_prepend_file='.$recorderFile, $this->workspace->root.'/bin/console', 'debug:router', ...$arguments, ...self::OPTIONS], $this->environment());

            // Because the hook loads the change's code, which may write a configuration value to either output, nothing the console prints in this run is repeated; only PHP's own error for a name declared twice, as PHP recorded it, is named.
            if (!$booted->succeeded()) {
                return 'debug:router exited with '.$booted->exitCode.$this->redeclarationIn($fatal);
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

        return ConsoleErrors::Repeated === $this->errors ? $failure.': '.$result->firstErrorLine() : $failure;
    }

    /**
     * @param list<string> $arguments
     *
     * @return list<array<mixed>>|string
     */
    private function withHidden(array $arguments, string $listed, string $subject): array|string
    {
        $listings = [];

        // Because Symfony serves a route and registers a command from a hidden service (an ID starting with a dot) too, and --show-hidden lists only those.
        foreach ([[], ['--show-hidden']] as $hidden) {
            $listing = $this->listing([...$arguments, ...$hidden], $listed, $subject);

            if (is_string($listing)) {
                return $listing;
            }

            $listings[] = $listing;
        }

        return $listings;
    }

    /**
     * @return array<string, string|false>
     */
    private function environment(): array
    {
        // Because a warmed prod container is never compiled again, it can hold routes the tree no longer has; each run builds the kernel in a cache of its own.
        return ['APP_CACHE_DIR' => $this->cache->path, 'APP_BUILD_DIR' => $this->cache->path, 'APP_DEBUG' => false, 'SHELL_VERBOSITY' => false];
    }

    // Because a PHP route file the kernel's boot already loaded is loaded again by the hook, a function or class it declares unguarded ends the run; that error names what to guard. Only the message PHP itself recorded counts, and only from its start, since an uncaught exception's message would follow "Uncaught"; the place PHP adds after the name is a machine path, so it is cut.
    private function redeclarationIn(string $fatal): string
    {
        $found = preg_match('/\A(Cannot redeclare (?:(?:function|class|interface|trait|enum) )?[\w\\\\\x80-\xff]+(?:::[\w\x80-\xff]+)?(?:\(\))?|Cannot declare (?:class|interface|trait|enum) [\w\\\\\x80-\xff]+, because the name is already in use)/', (string) file_get_contents($fatal), $error);

        return 1 === $found ? ': '.$error[1] : '';
    }

    private function decoded(string $json): mixed
    {
        try {
            return json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }
    }

    private function routesFrom(mixed $listed): ?RouteCollection
    {
        if (!is_array($listed)) {
            return null;
        }

        $routes = new RouteCollection();

        // Because JSON decoding turns a numeric route name such as "123" into an integer key, which still names a route.
        foreach ($listed as $name => $route) {
            if (!is_array($route) || !is_string($route['path'] ?? null) || !is_array($route['defaults'] ?? null)) {
                return null;
            }

            $host = $this->hostOf($route);

            if (null === $host) {
                return null;
            }

            $routes->add((string) $name, new Route($route['path'], $route['defaults'], host: $host));
        }

        return $routes;
    }

    /**
     * @param array<mixed> $route
     */
    private function hostOf(array $route): ?string
    {
        // Because the descriptor never prints a null host, a present key that holds no string fails closed instead of reading as absent.
        $host = array_key_exists('host', $route) ? $route['host'] : self::ANY_HOST;

        if (!is_string($host)) {
            return null;
        }

        // Because JsonDescriptor lists a route without a host as ANY, and the matcher merges a host's variables over the defaults just like the path's.
        return self::ANY_HOST === $host ? '' : $host;
    }

    private function unreadable(string $failure, ProcessResult $result): string
    {
        $line = ConsoleErrors::Repeated === $this->errors ? $result->firstErrorLine() : '';

        // Because the first error line falls back to the output, valid JSON in the wrong shape would be reported as its own error line.
        return '' === $line || json_validate($result->output) ? $failure : $failure.': '.$line;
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
