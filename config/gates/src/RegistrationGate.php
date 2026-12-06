<?php

declare(strict_types=1);

namespace Intakt\Gates;

use Intakt\Gates\Registration\CommandsRegisteredByAttribute;
use Intakt\Gates\Routing\RouteNamesFollowUseCases;
use Intakt\Gates\Routing\RoutesUseTheirAttributes;
use stdClass;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

final readonly class RegistrationGate implements RunsTheChangesCode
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

    // Because only the booted console resolves every import, environment and closure of the config, the attributes are read there with Symfony's own loader, for the environment the routes were listed in; Symfony calls a controller name that is a function before it looks up a service of that ID, so functions are read first, before loading a class may declare one; a class alias may name an application class under any namespace, so each name is answered with the class it reflects to, and only application classes have their attributes read, and of them only those an attribute import loaded, which Symfony's AttributeClassLoader records as a resource of the route collection, so a config route that copies an attribute nobody imports is told from it, and an abstract class, which no import loads, is answered with no routes; the kernel class comes first in the list, then the classes imports loaded, an empty name and the names to read; every name is autoloaded before one is read, since loading a later class may declare an earlier name's alias; a numeric route name reaches the loop as an integer key, so it is cast back to the string it is; the router lists each path with its container parameters resolved, so Symfony's own router resolves a path that holds a percent sign, with the parameters of a kernel booted for it, and one it cannot resolve is answered with no path.
    private const string READ_ATTRIBUTES = <<<'PHP'
        <?php

        use Symfony\Component\DependencyInjection\Container;
        use Symfony\Component\DependencyInjection\Exception\ExceptionInterface;
        use Symfony\Component\DependencyInjection\ParameterBag\ContainerBag;
        use Symfony\Component\Routing\DependencyInjection\Router;
        use Symfony\Component\Routing\Loader\AttributeRouteControllerLoader;
        use Symfony\Component\Routing\Loader\ClosureLoader;
        use Symfony\Component\Routing\Route;
        use Symfony\Component\Routing\RouteCollection;

        register_shutdown_function(static function (): void {
            $names = json_decode((string) file_get_contents(%1$s), true, 512, JSON_THROW_ON_ERROR);
            $kernelClass = array_shift($names);
            $imported = array_splice($names, 0, array_search('', $names, true));
            array_shift($names);
            $bag = null;
            $parameters = static function () use ($kernelClass, &$bag): ContainerBag {
                if (null === $bag) {
                    $kernel = new $kernelClass(%3$s, false);
                    $kernel->boot();
                    $bag = new ContainerBag($kernel->getContainer());
                }

                return $bag;
            };
            $listedPath = static function (string $path) use ($parameters): ?string {
                if (!str_contains($path, '%%')) {
                    return $path;
                }
                $routes = new RouteCollection();
                $routes->add('route', new Route($path));
                $loaders = new Container();
                $loaders->set('routing.loader', new ClosureLoader());
                try {
                    return new Router($loaders, static fn (): RouteCollection => $routes, [], null, $parameters())->getRouteCollection()->get('route')?->getPath();
                    // Boundary: answers with no path, because the router lists no route whose parameters it cannot resolve, so no listed route can match it.
                } catch (ExceptionInterface) {
                    return null;
                }
            };
            $read = ['functions' => array_values(array_filter($names, function_exists(...))), 'routes' => []];
            $loader = new AttributeRouteControllerLoader(%3$s);
            array_map(class_exists(...), $names);
            foreach (array_filter($names, static fn (string $name): bool => class_exists($name, false)) as $spelled) {
                $class = new ReflectionClass($spelled)->getName();
                $routes = [];
                if (0 === strncasecmp($class, 'Intakt\\', 7) && in_array($class, $imported, true)) {
                    foreach ($loader->load($class)->all() as $name => $route) {
                        $routes[] = ['name' => (string) $name, 'path' => $listedPath($route->getPath()), 'controller' => $route->getDefault('_controller')];
                    }
                }
                $read['routes'][$spelled] = ['class' => $class, 'routes' => $routes];
            }
            file_put_contents(%2$s, json_encode($read, JSON_THROW_ON_ERROR));
        });

        PHP;

    // Because Symfony serves a route named by service ID with the object the container builds, only building that service in the booted kernel tells which class a factory returns; a generated lazy proxy answers for the object it wraps, since Symfony calls that; a closure or an object of an anonymous class names no class and method whose attributes could be read, so it answers with no name; every name a route without a function gives is looked up first, listed or not: an object the booting kernel has set answers for itself, a name the container cannot give answers null, since Symfony then makes the class of that name, and a name it gives that the listing hides and boot has not built is built, since nothing else tells what it serves; each service is built, and each lazy one made, in a kernel booted for it alone, since a factory may change what another route's service is; a name only function routes give is asked for with has() alone and answers with no name, since Symfony never calls its service; the kernel class comes first in the list, then the IDs to build, an empty name, every name to look up, an empty name, those of them the listing does not name, an empty name and the names only function routes give; an error while building is answered by its class alone, since its message may hold a password, and the gate fails closed.
    private const string BUILD_SERVICES = <<<'PHP'
        <?php

        use Symfony\Component\VarExporter\LazyObjectInterface;

        register_shutdown_function(static function (): void {
            $ids = json_decode((string) file_get_contents(%1$s), true, 512, JSON_THROW_ON_ERROR);
            $kernelClass = array_shift($ids);
            $booted = static function () use ($kernelClass) {
                $kernel = new $kernelClass(%3$s, false);
                $kernel->boot();

                return $kernel->getContainer();
            };
            $nameOf = static fn (object $service): string => $service instanceof Closure || new ReflectionClass($service)->isAnonymous() ? '' : get_class($service);
            $next = static function () use (&$ids): array {
                $list = array_splice($ids, 0, array_search('', $ids, true));
                array_shift($ids);

                return $list;
            };
            $alone = $next();
            $looked = $next();
            $unlisted = $next();
            $container = $booted();
            $answer = ['served' => array_map(static fn (string $id): ?string => $container->has($id) ? '' : null, array_combine($ids, $ids))];
            foreach ($looked as $id) {
                if (!$container->has($id)) {
                    $answer['served'][$id] = null;
                } elseif ($container->initialized($id)) {
                    $service = $container->get($id);
                    if ($service instanceof LazyObjectInterface) {
                        $alone[] = $id;
                    } else {
                        $answer['served'][$id] = $nameOf($service);
                    }
                } elseif (in_array($id, $unlisted, true)) {
                    $alone[] = $id;
                }
            }
            foreach ($alone as $id) {
                if (array_key_exists($id, $answer['served'])) {
                    continue;
                }
                try {
                    $service = $booted()->get($id);
                    $answer['served'][$id] = $nameOf($service instanceof LazyObjectInterface ? $service->initializeLazyObject() : $service);
                    // Boundary: answers with the error's class only and ends the hook, because any failure of a factory must fail the gate without its message, which may hold a password, and without the service ID, which the console resolved from the route's controller.
                } catch (Throwable $error) {
                    $answer = ['failed' => 'a controller service a route names cannot be built: '.strtok(get_class($error), "\0")];
                    break;
                }
            }
            file_put_contents(%2$s, json_encode($answer, JSON_THROW_ON_ERROR | JSON_FORCE_OBJECT));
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
            $outcome = $this->outcomeIn(new BootedConsole($workspace, $cache, ConsoleErrors::Withheld));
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
        $routeFindings = $this->routeFindingsIn($console);

        if (is_string($routeFindings)) {
            return $routeFindings;
        }

        $commandFindings = new CommandsRegisteredByAttribute($console)->findings();

        return is_string($commandFindings) ? $commandFindings : [...$routeFindings, ...$commandFindings];
    }

    /**
     * @return list<string>|string
     */
    private function routeFindingsIn(BootedConsole $console): array|string
    {
        $routes = $console->routes();

        if (is_string($routes)) {
            return $routes;
        }

        $listings = $console->containerListing();

        if (is_string($listings)) {
            return $listings;
        }

        return $this->judged($routes, $listings, $console);
    }

    /**
     * @param list<array<mixed>> $listings
     *
     * @return list<string>|string
     */
    private function judged(RouteCollection $routes, array $listings, BootedConsole $console): array|string
    {
        $listed = RouteNamesFollowUseCases::classOfServiceFrom(...$listings);

        if (null === $listed) {
            return 'debug:container printed no service list in JSON, so controllers named by service ID cannot be read';
        }

        // Because a synthetic service is whatever object is set at run time, its declared class says nothing and it stands for no name; only the kernel is known to be the class listed.
        $listed = array_diff_key(array_fill_keys($this->servicesIn($listings, 'synthetic'), ''), ['kernel' => '']) + $listed;
        $loaded = $this->loadedRoutes(new RoutesUseTheirAttributes($listed, [], [])->namesToReadIn($routes), $listed, $console);

        if (is_string($loaded)) {
            return self::UNREADABLE.$loaded;
        }

        // Because an object may serialize to a function's name or to two strings, a controller that is neither a string nor a pair of them in PHP is judged as one that names nothing, whatever the console's JSON shows; the hook describes such a controller as null too, since serializing it would call it.
        foreach ($loaded['unnamed'] as $name) {
            $routes->get($name)?->setDefault('_controller', null);
        }

        // Because the gate tells attribute routes by the objects its own load made, a collection that differs from the one the kernel loaded while it booted, or from the one the console listed, cannot be judged, and the gate fails closed.
        $changed = [] === $loaded['changed'] ? $this->routesThatDiffer($routes, $loaded['routes']) : $loaded['changed'];

        if ([] !== $changed) {
            return ['The routes "'.implode('", "', $changed).'" differ between loads of the route collection (the console\'s listing, the load while the kernel booted, the load the gate made), so the gate cannot judge a route collection that changes between loads. Make the routes the same on every load.'];
        }

        $read = $this->attributeRoutesOf(new RoutesUseTheirAttributes($listed, [], [])->namesToReadIn($routes), $loaded['classes'], $console);

        if (is_string($read)) {
            return self::UNREADABLE.$read;
        }

        // Because Symfony calls a function before it looks up a service of the same ID, a service is built only for a route that names no function, so a factory Symfony never calls cannot fail the gate.
        $rule = new RoutesUseTheirAttributes($listed, [], $read['functions']);
        $named = new RoutesUseTheirAttributes($listed, [], [])->targetsIn($routes);
        $served = $rule->targetsIn($routes);
        $build = $rule->servicesToBuildIn($routes, $this->servicesIn($listings, 'factory_method', 'factory_function'));
        $unlisted = array_diff($served, array_map(strval(...), array_keys($listed)));
        $classOfService = $this->servedClassesOf([] === $named ? [] : [...$build, '', ...$served, '', ...$unlisted, '', ...array_diff($named, $served)], $listed, $console);

        if (is_string($classOfService)) {
            return 'the controller services that routes name could not be built in the booted console, so the class each serves cannot be told: '.$classOfService;
        }

        if ([] !== array_diff_assoc($classOfService, $listed)) {
            $read = $this->attributeRoutesOf(new RoutesUseTheirAttributes($classOfService, [], $read['functions'])->namesToReadIn($routes), $loaded['classes'], $console);
        }

        if (is_string($read)) {
            return self::UNREADABLE.$read;
        }

        return new RoutesUseTheirAttributes($classOfService, $read['routes'], $read['functions'], $loaded['configured'])->findingsIn($routes);
    }

    /**
     * @param list<array<mixed>> $listings
     *
     * @return list<string>
     */
    private function servicesIn(array $listings, string ...$marks): array
    {
        $definitions = array_replace(...array_map(static fn (array $listing): array => (array) ($listing['definitions'] ?? []), $listings));
        $aliases = array_replace(...array_map(static fn (array $listing): array => (array) ($listing['aliases'] ?? []), $listings));
        $built = array_filter($definitions, static fn (mixed $definition): bool => is_array($definition) && array_any($marks, static fn (string $mark): bool => false !== ($definition[$mark] ?? false)));
        // Because the compiled container points every alias straight at a definition, an alias is marked where its definition is.
        $aliased = array_filter($aliases, static fn (mixed $alias): bool => is_array($alias) && is_string($alias['service'] ?? null) && isset($built[$alias['service']]));

        return array_map(strval(...), array_keys($built + $aliased));
    }

    /**
     * @param list<string>              $names
     * @param array<int|string, string> $listed
     *
     * @return array{classes: list<string>, unnamed: list<string>, configured: list<string>, changed: list<string>, routes: array<int|string, list<mixed>>|null}|string
     */
    private function loadedRoutes(array $names, array $listed, BootedConsole $console): array|string
    {
        // Because every route the console's JSON does not already refuse gives a name to read, routes that give none need no look at their real values.
        if ([] === $names) {
            return ['classes' => [], 'unnamed' => [], 'configured' => [], 'changed' => [], 'routes' => null];
        }

        $kernel = $listed['kernel'] ?? null;

        if (null === $kernel) {
            return 'the service list names no kernel class';
        }

        // Because --help describes the command instead of running it, the console loads no routes before the hook does.
        $answer = $console->answerAtShutdown(self::READ_IMPORTS, [$kernel], ['--help']);

        if (is_string($answer)) {
            return $answer;
        }

        $changed = $this->stringsIn($answer->changed ?? []);

        if (null === $changed) {
            return 'the answer holds no list of routes that changed between loads';
        }

        if ([] !== $changed) {
            return ['classes' => [], 'unnamed' => [], 'configured' => [], 'changed' => $changed, 'routes' => null];
        }

        $routes = $this->routesIn($answer->routes ?? null);

        if (null === $routes) {
            return 'the answer holds no list of the routes the hook loaded';
        }

        $classes = $this->stringsIn($answer->classes ?? null);
        $unnamed = $this->stringsIn($answer->unnamed ?? null);
        $configured = $this->stringsIn($answer->configured ?? null);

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

        // Because the console's answer keeps its JSON objects and the listing's defaults are arrays, it is decoded once more; the hook describes its routes with the descriptor debug:router uses, so a value reads as it does in the listing.
        $described = (array) json_decode(json_encode($answered, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
        $routes = [];

        foreach ($described as $name => $route) {
            $host = is_array($route) ? $route['host'] ?? 'ANY' : null;

            if (!is_array($route) || !is_string($route['path'] ?? null) || !is_array($route['defaults'] ?? null) || !is_string($host)) {
                return null;
            }

            $routes[$name] = [$route['path'], 'ANY' === $host ? '' : $host, $route['defaults']];
        }

        return $routes;
    }

    /**
     * @param array<int|string, list<mixed>>|null $loaded
     *
     * @return list<string>
     */
    private function routesThatDiffer(RouteCollection $listed, ?array $loaded): array
    {
        if (null === $loaded) {
            return [];
        }

        $listing = array_map(static fn (Route $route): array => [$route->getPath(), $route->getHost(), $route->getDefaults()], $listed->all());
        $differ = array_diff_key($listing, $loaded) + array_diff_key($loaded, $listing) + array_filter(array_intersect_key($listing, $loaded), static fn (array $route, int|string $name): bool => $route != $loaded[$name], ARRAY_FILTER_USE_BOTH);

        return array_map(strval(...), array_keys($differ));
    }

    /**
     * @return list<string>|null
     */
    private function stringsIn(mixed $answered): ?array
    {
        $strings = is_array($answered) ? array_values(array_filter($answered, is_string(...))) : null;

        return $strings === $answered ? $strings : null;
    }

    /**
     * @param list<string> $names
     * @param list<string> $kernelAndImports
     *
     * @return array{routes: array<mixed>, functions: list<string>}|string
     */
    private function attributeRoutesOf(array $names, array $kernelAndImports, BootedConsole $console): array|string
    {
        if ([] === $names) {
            return ['routes' => [], 'functions' => []];
        }

        $answer = $this->answerTo(self::READ_ATTRIBUTES, [...$kernelAndImports, '', ...$names], $console);

        if (is_string($answer)) {
            return $answer;
        }

        $functions = $this->stringsIn($answer['functions'] ?? null);

        if (null === $functions) {
            return 'the answer holds no list of functions';
        }

        return is_array($answer['routes'] ?? null) ? ['routes' => $answer['routes'], 'functions' => $functions] : 'the answer holds no routes';
    }

    /**
     * @param list<string> $names
     *
     * @return array<mixed>|string
     */
    private function answerTo(string $hook, array $names, BootedConsole $console): array|string
    {
        $answer = $console->answerAtShutdown($hook, $names);

        // Because the console's answer keeps its JSON objects and the rule reads arrays, it is decoded once more.
        return is_string($answer) ? $answer : (array) json_decode(json_encode($answer, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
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

        $answer = $this->answerTo(self::BUILD_SERVICES, [$kernel, ...$ids], $console);

        // Because a factory may write a password to the error output too, nothing of that output is repeated.
        if (is_string($answer)) {
            return 'the console run that looks them up and builds them failed';
        }

        return is_string($answer['failed'] ?? null) ? $answer['failed'] : $this->classesIn($answer['served'] ?? null, $listed) ?? 'the answer holds no class for each service';
    }

    /**
     * @param array<int|string, string> $listed
     *
     * @return array<int|string, string>|null
     */
    private function classesIn(mixed $answer, array $listed): ?array
    {
        if (!is_array($answer)) {
            return null;
        }

        // Because a name the container neither lists nor gives names a class or nothing at all, it stays as the route spells it.
        $known = array_filter($answer, static fn (mixed $class, int|string $id): bool => null !== $class || isset($listed[$id]), ARRAY_FILTER_USE_BOTH);
        $classes = [];

        foreach ($known as $id => $class) {
            $class ??= strval($id);

            if (!is_string($class)) {
                return null;
            }

            $classes[$id] = $class;
        }

        return $classes + $listed;
    }
}
