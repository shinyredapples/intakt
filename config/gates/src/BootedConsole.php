<?php

declare(strict_types=1);

namespace Intakt\Gates;

use Closure;
use JsonException;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

final readonly class BootedConsole
{
    // Because the shipped routes and commands are the ones a user reaches; the dev and test environments only add other vendors' tools.
    public const string ENVIRONMENT = 'prod';

    // Because only the booted console knows the classes the kernel loaded under the spelling they declare and the attributes they carry, a question about them is answered there.
    private const string ANSWER_AT_SHUTDOWN = <<<'PHP'
        <?php

        register_shutdown_function(static function (): void {
            // Because an error thrown here would replace the console's own exit code and error line, it is only printed and leaves no answer.
            try {
                $question = json_decode((string) file_get_contents(%s), true, 512, JSON_THROW_ON_ERROR);
                file_put_contents(%s, json_encode((%s)($question), JSON_THROW_ON_ERROR));
            } catch (Throwable $error) {
                fwrite(STDERR, $error->getMessage()."\n");
            }
        });

        PHP;

    private const array OPTIONS = ['--format=json', '--env='.self::ENVIRONMENT, '--no-ansi', '--no-interaction'];

    /**
     * @param array<string, string|false> $environment
     */
    private function __construct(private Workspace $workspace, private array $environment)
    {
    }

    /**
     * @param Closure(self): (list<string>|string) $read
     *
     * @return list<string>|string
     */
    public static function read(Workspace $workspace, string $subject, Closure $read): array|string
    {
        if (!is_file($workspace->root.'/bin/console')) {
            return 'bin/console not found, so '.$subject.' cannot be read';
        }

        $cache = ScratchDirectory::create('intakt-console');

        if (!$cache instanceof ScratchDirectory) {
            return 'no temporary cache directory could be created, so '.$subject.' cannot be read';
        }

        try {
            // Because a warmed prod container is never compiled again, it can hold routes and services the tree no longer has; each run builds the kernel in a cache of its own.
            return $read(new self($workspace, ['APP_CACHE_DIR' => $cache->path, 'APP_BUILD_DIR' => $cache->path, 'APP_DEBUG' => false, 'SHELL_VERBOSITY' => false]));
        } finally {
            $cache->discard();
        }
    }

    public function routes(): RouteCollection|string
    {
        $listing = $this->listing('debug:router');

        if (!$listing->succeeded()) {
            return 'debug:router exited with '.$listing->exitCode.': '.$listing->firstErrorLine();
        }

        return $this->routesFrom($listing->output) ?? $this->unreadable('debug:router printed no route list in JSON, so the routes cannot be read', $listing);
    }

    /**
     * @return array<string, string>|string
     */
    public function classOfService(): array|string
    {
        // Because a route may name its controller by service ID, the services' classes say which class serves it.
        $listed = $this->containerListing('controllers named by service ID');

        if (is_string($listed)) {
            return $listed;
        }

        [$definitions, $aliases] = $listed;
        // Because a visible alias may point at a hidden definition and the other way round, both listings are joined before aliases are resolved.
        $classes = $this->definedClasses($definitions);

        return $classes + $this->aliasedClasses($aliases, $classes);
    }

    /**
     * @return array<mixed>|string
     */
    public function definitionsTagged(string $tag): array|string
    {
        $listed = $this->containerListing('the services tagged '.$tag, '--tag='.$tag);

        return is_string($listed) ? $listed : $listed[0];
    }

    /**
     * @return array<string, mixed>|string
     */
    public function parameters(): array|string
    {
        $listing = $this->listing('debug:container', '--parameters');

        if (!$listing->succeeded()) {
            return 'debug:container exited with '.$listing->exitCode.': '.$listing->firstErrorLine();
        }

        $listed = $this->decoded($listing->output);

        if (!is_array($listed)) {
            return $this->unreadable('debug:container printed no parameter list in JSON, so the container parameters cannot be read', $listing);
        }

        $parameters = [];

        foreach ($listed as $name => $value) {
            $parameters[(string) $name] = $value;
        }

        return $parameters;
    }

    // Because the reflection is the source of a closure, it runs inside the booted console, where it takes the question and returns the answer.
    /**
     * @param array<mixed> $question
     *
     * @return array<mixed>|string
     */
    public function answer(string $reflection, array $question): array|string
    {
        $scratch = ScratchDirectory::create('intakt-console-answer');

        if (!$scratch instanceof ScratchDirectory) {
            return 'no temporary directory could be created for the question';
        }

        try {
            // Because a question may exceed what one command line argument may hold, it goes through a file, and the answer goes to a file so nothing the console prints can mix into it.
            $asked = $scratch->path.'/question.json';
            $answer = $scratch->path.'/answer.json';
            $hook = $scratch->path.'/answer.php';
            file_put_contents($asked, json_encode($question, JSON_THROW_ON_ERROR));
            file_put_contents($hook, sprintf(self::ANSWER_AT_SHUTDOWN, var_export($asked, true), var_export($answer, true), $reflection));
            $booted = $this->workspace->command([PHP_BINARY, '-d', 'auto_prepend_file='.$hook, $this->workspace->root.'/bin/console', 'debug:router', ...self::OPTIONS], $this->environment);

            if (!$booted->succeeded()) {
                return 'debug:router exited with '.$booted->exitCode.': '.$booted->firstErrorLine();
            }

            $answered = is_file($answer) ? $this->decoded((string) file_get_contents($answer)) : null;

            return is_array($answered) ? $answered : $this->unreadable('the booted console wrote no answer in JSON', $booted);
        } finally {
            $scratch->discard();
        }
    }

    private function listing(string ...$arguments): ProcessResult
    {
        return $this->workspace->command([PHP_BINARY, $this->workspace->root.'/bin/console', ...array_values($arguments), ...self::OPTIONS], $this->environment);
    }

    private function routesFrom(string $json): ?RouteCollection
    {
        $listed = $this->decoded($json);

        if (!is_array($listed)) {
            return null;
        }

        $routes = new RouteCollection();

        // Because json_decode() turns a numeric name such as "123" into an integer key, every key is read back as the string it was.
        foreach ($listed as $name => $route) {
            if (!is_array($route) || !is_string($route['path'] ?? null) || !is_array($route['defaults'] ?? null)) {
                return null;
            }

            $routes->add((string) $name, new Route($route['path'], $route['defaults']));
        }

        return $routes;
    }

    // Because a console that exits 0 may still have printed why it gave no JSON, its first error line goes with the finding.
    private function unreadable(string $reason, ProcessResult $listing): string
    {
        $line = $listing->firstErrorLine();

        return '' === $line ? $reason : $reason.': '.$line;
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
     * @return array{array<mixed>, array<mixed>}|string
     */
    private function containerListing(string $purpose, string ...$selection): array|string
    {
        $listings = [
            $this->listing('debug:container', ...$selection),
            // Because Symfony serves a route and runs a command from a hidden service (an ID starting with a dot) too, and --show-hidden lists only those.
            $this->listing('debug:container', '--show-hidden', ...$selection),
        ];

        $definitions = [];
        $aliases = [];

        foreach ($listings as $listing) {
            if (!$listing->succeeded()) {
                return 'debug:container exited with '.$listing->exitCode.': '.$listing->firstErrorLine();
            }

            $listed = $this->decoded($listing->output);

            if (!is_array($listed) || !is_array($listed['definitions'] ?? null) || !is_array($listed['aliases'] ?? [])) {
                return $this->unreadable('debug:container printed no service list in JSON, so '.$purpose.' cannot be read', $listing);
            }

            $definitions += $listed['definitions'];
            $aliases += $listed['aliases'] ?? [];
        }

        return [$definitions, $aliases];
    }

    /**
     * @param array<mixed> $definitions
     *
     * @return array<string, string>
     */
    private function definedClasses(array $definitions): array
    {
        $classes = [];

        foreach ($definitions as $id => $definition) {
            if (is_array($definition) && is_string($definition['class'] ?? null)) {
                $classes[(string) $id] = $definition['class'];
            }
        }

        return $classes;
    }

    /**
     * @param array<mixed>          $aliases
     * @param array<string, string> $classes
     *
     * @return array<string, string>
     */
    private function aliasedClasses(array $aliases, array $classes): array
    {
        $aliased = [];

        // Because the compiled container points every alias straight at a definition, even one declared as an alias of an alias.
        foreach ($aliases as $id => $alias) {
            $target = is_array($alias) ? ($alias['service'] ?? null) : null;

            if (is_string($target) && isset($classes[$target])) {
                $aliased[(string) $id] = $classes[$target];
            }
        }

        return $aliased;
    }
}
