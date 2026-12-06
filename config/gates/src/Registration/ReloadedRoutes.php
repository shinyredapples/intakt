<?php

declare(strict_types=1);

namespace Intakt\Gates\Registration;

use Intakt\Gates\BootedConsole;
use stdClass;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

final readonly class ReloadedRoutes
{
    // Because a PHP route file may declare a function or class, which a second load in one process would declare again, the classes attribute imports loaded are read in a run whose command loads no routes, so this hook's load is the only one; because the console's JSON turns an object into whatever it serializes to, a controller's type is judged here, on the value Symfony serves, without calling anything of it, and the answer carries route names alone; because a later config route replaces an attribute route of the same name with another object, whatever it repeats, each attribute class loader the routing loaders hold, also inside an attribute file or folder loader, is wrapped before the load, after the kernel booted untouched, since its own boot may expect no container yet, and a collection that boot already loaded is dropped from the router so the wrapped loaders load it again (a PHP route file that declares a function then fails, as it would in any second load), to record the route objects it makes, an import's prefix or host changes those objects in place, and every listed route that is not one of them is answered as configured; the routes are described with the descriptor debug:router uses, so an enum default reads as it does in the listing, and a controller judged as naming nothing is described as null, since serializing it would call it.
    private const string READ_IMPORTS = <<<'PHP'
        <?php

        use Symfony\Bundle\FrameworkBundle\Console\Descriptor\JsonDescriptor;
        use Symfony\Component\Config\Loader\LoaderResolver;
        use Symfony\Component\Config\Resource\ReflectionClassResource;
        use Symfony\Component\Config\Resource\ResourceInterface;
        use Symfony\Component\Console\Output\BufferedOutput;
        use Symfony\Component\Routing\Loader\AttributeClassLoader;
        use Symfony\Component\Routing\Loader\AttributeFileLoader;
        use Symfony\Component\Routing\Route;
        use Symfony\Component\Routing\RouteCollection;
        use Symfony\Component\Routing\Router;

        register_shutdown_function(static function (): void {
            [$kernelClass] = json_decode((string) file_get_contents(%1$s), true, 512, JSON_THROW_ON_ERROR);
            $kernel = new $kernelClass(%3$s, false);
            $kernel->boot();
            $made = new SplObjectStorage();
            $recorded = static fn (AttributeClassLoader $loader): AttributeClassLoader => new class($loader, $made) extends AttributeClassLoader {
                public function __construct(private readonly AttributeClassLoader $loader, private readonly SplObjectStorage $made)
                {
                }

                public function load(mixed $class, ?string $type = null): RouteCollection
                {
                    $routes = $this->loader->load($class, $type);
                    array_map($this->made->attach(...), array_values($routes->all()));

                    return $routes;
                }

                public function supports(mixed $resource, ?string $type = null): bool
                {
                    return $this->loader->supports($resource, $type);
                }

                protected function configureRoute(Route $route, ReflectionClass $class, ReflectionMethod $method, object $attr): void
                {
                }
            };
            $loading = $kernel->getContainer()->get('routing.loader');
            $loaders = array_map(static function (object $loader) use ($recorded): object {
                if ($loader instanceof AttributeFileLoader) {
                    Closure::bind(static function (AttributeFileLoader $file) use ($recorded): void {
                        $file->loader = $recorded($file->loader);
                    }, null, AttributeFileLoader::class)($loader);
                }

                return $loader instanceof AttributeClassLoader ? $recorded($loader) : $loader;
            }, $loading->getResolver()->getLoaders());
            $loading->setResolver(new LoaderResolver($loaders));
            $router = $kernel->getContainer()->get('router');
            $booted = $router instanceof Router ? Closure::bind(static function (Router $router): ?RouteCollection {
                $collection = $router->collection ?? null;
                unset($router->collection);

                return $collection;
            }, null, Router::class)($router) : null;
            $routes = $router->getRouteCollection();
            $fields = static fn (Route $route): array => [$route->getPath(), $route->getDefaults(), $route->getRequirements(), $route->getOptions(), $route->getHost(), $route->getSchemes(), $route->getMethods(), $route->getCondition()];
            $before = $booted?->all() ?? [];
            $after = null === $booted ? [] : $routes->all();
            $changed = array_diff_key($before, $after) + array_diff_key($after, $before) + array_filter(array_intersect_key($before, $after), static fn (Route $route, int|string $name): bool => $fields($route) != $fields($after[$name]), ARRAY_FILTER_USE_BOTH);
            if ([] !== $changed) {
                file_put_contents(%2$s, json_encode(['changed' => array_map(strval(...), array_keys($changed))], JSON_THROW_ON_ERROR));

                return;
            }
            $configured = array_keys(array_filter($routes->all(), static fn (Route $route): bool => !$made->contains($route)));
            $loaded = array_filter($routes->getResources(), static fn (ResourceInterface $resource): bool => $resource instanceof ReflectionClassResource);
            $classes = array_map(static fn (ResourceInterface $resource): string => substr((string) $resource, strlen('reflection.')), array_values($loaded));
            $set = array_filter(array_map(static fn (Route $route): array => $route->getDefaults(), $routes->all()), static fn (array $defaults): bool => array_key_exists('_controller', $defaults));
            $isPair = static fn (mixed $controller): bool => is_array($controller) && 2 === count($controller) && is_string($controller[0] ?? null) && is_string($controller[1] ?? null);
            $unnamed = array_filter($set, static fn (array $defaults): bool => !is_string($defaults['_controller']) && !$isPair($defaults['_controller']));
            $copies = new RouteCollection();
            foreach ($routes->all() as $name => $route) {
                $copies->add((string) $name, array_key_exists($name, $unnamed) ? (clone $route)->setDefault('_controller', null) : $route);
            }
            $described = new BufferedOutput();
            new JsonDescriptor()->describe($described, $copies);
            file_put_contents(%2$s, json_encode(['classes' => $classes, 'unnamed' => array_map(strval(...), array_keys($unnamed)), 'configured' => array_map(strval(...), $configured), 'routes' => json_decode($described->fetch(), false, 512, JSON_THROW_ON_ERROR)], JSON_THROW_ON_ERROR));
        });

        PHP;

    private const array NONE = ['classes' => [], 'unnamed' => [], 'configured' => [], 'changed' => [], 'routes' => null];

    public function __construct(private BootedConsole $console)
    {
    }

    /**
     * @param list<string>              $names
     * @param array<int|string, string> $listed
     *
     * @return array{classes: list<string>, unnamed: list<string>, configured: list<string>, changed: list<string>, routes: array<int|string, list<mixed>>|null}|string
     */
    public function loadedFor(array $names, array $listed): array|string
    {
        // Because every route the console's JSON does not already refuse gives a name to read, routes that give none need no look at their real values.
        if ([] === $names) {
            return self::NONE;
        }

        $kernel = $listed['kernel'] ?? null;

        if (null === $kernel) {
            return 'the service list names no kernel class';
        }

        // Because --help describes the command instead of running it, the console loads no routes before the hook does.
        $answer = $this->console->answerAtShutdown(self::READ_IMPORTS, [$kernel], ['--help']);

        if (is_string($answer)) {
            return $answer;
        }

        $changed = self::stringsIn($answer->changed ?? []);

        if (null === $changed) {
            return 'the answer holds no list of routes that changed between loads';
        }

        return [] === $changed ? $this->listsIn($answer, $kernel) : ['changed' => $changed] + self::NONE;
    }

    /**
     * @param array<int|string, list<mixed>>|null $loaded
     *
     * @return list<string>
     */
    public static function thatDiffer(RouteCollection $listed, ?array $loaded): array
    {
        if (null === $loaded) {
            return [];
        }

        $listing = array_map(static fn (Route $route): array => [$route->getPath(), $route->getHost(), $route->getDefaults()], $listed->all());
        $differ = array_diff_key($listing, $loaded) + array_diff_key($loaded, $listing) + array_filter(array_intersect_key($listing, $loaded), static fn (array $route, int|string $name): bool => $route !== $loaded[$name], ARRAY_FILTER_USE_BOTH);

        return array_map(strval(...), array_keys($differ));
    }

    /**
     * @return list<string>|null
     */
    public static function stringsIn(mixed $answered): ?array
    {
        $strings = is_array($answered) ? array_values(array_filter($answered, is_string(...))) : null;

        return $strings === $answered ? $strings : null;
    }

    /**
     * @return array{classes: list<string>, unnamed: list<string>, configured: list<string>, changed: list<string>, routes: array<int|string, list<mixed>>}|string
     */
    private function listsIn(stdClass $answer, string $kernel): array|string
    {
        $routes = $this->routesIn($answer->routes ?? null);

        if (null === $routes) {
            return 'the answer holds no list of the routes the hook loaded';
        }

        $classes = self::stringsIn($answer->classes ?? null);
        $unnamed = self::stringsIn($answer->unnamed ?? null);
        $configured = self::stringsIn($answer->configured ?? null);

        if (in_array(null, [$classes, $unnamed, $configured], true)) {
            return 'the answer holds no list of imported classes, of routes that name no controller or of routes no attribute loader made';
        }

        return ['classes' => [$kernel, ...$classes], 'unnamed' => $unnamed, 'configured' => $configured, 'changed' => [], 'routes' => $routes];
    }

    /**
     * @return array<int|string, list<mixed>>|null
     */
    private function routesIn(mixed $answered): ?array
    {
        if (!is_array($answered) && !$answered instanceof stdClass) {
            return null;
        }

        // Because the console's answer keeps its JSON objects and the listing's defaults are arrays, it is decoded once more.
        $described = (array) json_decode(json_encode($answered, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
        $routes = array_map($this->routeIn(...), $described);

        return in_array(null, $routes, true) ? null : $routes;
    }

    /**
     * @return list<mixed>|null
     */
    private function routeIn(mixed $described): ?array
    {
        $host = is_array($described) ? $described['host'] ?? 'ANY' : null;

        if (!is_array($described) || !is_string($described['path'] ?? null) || !is_array($described['defaults'] ?? null) || !is_string($host)) {
            return null;
        }

        // Because debug:router describes a route without a host as ANY, and the listing read from it holds an empty host, ANY reads as empty.
        return [$described['path'], 'ANY' === $host ? '' : $host, $described['defaults']];
    }
}
