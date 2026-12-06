<?php

declare(strict_types=1);

namespace Intakt\Gates;

use Intakt\Gates\Registration\CommandsRegisteredByAttribute;
use Intakt\Gates\Routing\RouteNamesFollowUseCases;
use Intakt\Gates\Routing\RoutesUseTheirAttributes;
use Symfony\Component\Routing\RouteCollection;

final readonly class RegistrationGate implements RunsTheChangesCode
{
    // Because each hook is one PHP file the console prepends, its parts share one header and run inside one shutdown function, so no variable of theirs meets the console's own.
    private const string HOOK_HEAD = <<<'PHP'
        <?php

        use Symfony\Component\Config\Loader\LoaderResolver;
        use Symfony\Component\Config\Loader\LoaderResolverInterface;
        use Symfony\Component\Config\Resource\ReflectionClassResource;
        use Symfony\Component\Config\Resource\ResourceInterface;
        use Symfony\Component\DependencyInjection\Container;
        use Symfony\Component\DependencyInjection\Exception\ExceptionInterface;
        use Symfony\Component\DependencyInjection\ParameterBag\ContainerBag;
        use Symfony\Component\Routing\DependencyInjection\Router as ResolvingRouter;
        use Symfony\Component\Routing\Loader\AttributeClassLoader;
        use Symfony\Component\Routing\Loader\AttributeRouteControllerLoader;
        use Symfony\Component\Routing\Loader\ClosureLoader;
        use Symfony\Component\Routing\Route;
        use Symfony\Component\Routing\RouteCollection;
        use Symfony\Component\Routing\Router;

        register_shutdown_function(static function (): void {

        PHP;

    // Because a PHP route file may declare a function or class, which a second load in one process would declare again, the classes attribute imports loaded are read in a run whose command loads no routes, so this hook's load is the only one unless the kernel's own boot already loaded the routes, and then a PHP route file's declaration stops the run and the gate fails closed; the kernel boots untouched, since preparing it otherwise would change what its boot() sees, and only then is every AttributeClassLoader the router's resolver and its loaders hold wrapped, so the routes each import produced are known as objects, after the import's prefixes and defaults, and a config route that replaces one under its final name is told from it whatever it repeats and whatever controller it names, or none; because the console's JSON turns an object into whatever it serializes to, a controller's type is judged here, on the value Symfony serves, without calling anything of it, and the answer carries route and class names alone.
    private const string IMPORTS_PART = <<<'PHP'
            $readImports = static function (string $kernelClass): array {
            $kernel = new $kernelClass(%3$s, false);
            $kernel->boot();
            $container = $kernel->getContainer();
            // Because a replaced route must stay known after config takes its name, the produced routes are held strongly, each with its name, canonical name and the class it was read from.
            $produced = new SplObjectStorage();
            $wrappers = new WeakMap();
            $wrapped = static function (AttributeClassLoader $inner) use ($produced, $wrappers): AttributeClassLoader {
                return $wrappers[$inner] ??= new class($inner, $produced) extends AttributeClassLoader {
                    public function __construct(private readonly AttributeClassLoader $inner, private readonly SplObjectStorage $produced)
                    {
                        parent::__construct();
                    }

                    public function load(mixed $class, ?string $type = null): RouteCollection
                    {
                        $routes = $this->inner->load($class, $type);
                        // Because the collection's resources name the class as it is declared, the class is kept under that spelling, so a class read here is told from one only an unwrapped loader read.
                        $read = $class instanceof ReflectionClass ? $class->getName() : (is_string($class) && class_exists($class) ? new ReflectionClass($class)->getName() : '');
                        foreach ($routes->all() as $name => $route) {
                            // Because Symfony's addNamePrefix() prefixes _canonical_route alone of a route's values, that default carries every name prefix an import later applies, so the route's final name can be told.
                            $canonical = $route->getDefault('_canonical_route');
                            $canonical = is_string($canonical) ? $canonical : (string) $name;
                            $route->setDefault('_canonical_route', $canonical);
                            $this->produced[$route] = [(string) $name, $canonical, $read];
                        }

                        return $routes;
                    }

                    public function supports(mixed $resource, ?string $type = null): bool
                    {
                        return $this->inner->supports($resource, $type);
                    }

                    public function setRouteAttributeClass(string $class): void
                    {
                        $this->inner->setRouteAttributeClass($class);
                    }

                    public function setResolver(LoaderResolverInterface $resolver): void
                    {
                        $this->inner->setResolver($resolver);
                    }

                    public function getResolver(): LoaderResolverInterface
                    {
                        return $this->inner->getResolver();
                    }

                    protected function configureRoute(Route $route, ReflectionClass $class, ReflectionMethod $method, object $attr): void
                    {
                    }
                };
            };
            $resolver = $container->get('routing.loader')->getResolver();
            if ($resolver instanceof LoaderResolver) {
                $loaders = $resolver->getLoaders();
                new ReflectionProperty(LoaderResolver::class, 'loaders')->setValue($resolver, array_map(static fn (object $loader): object => $loader instanceof AttributeClassLoader ? $wrapped($loader) : $loader, $loaders));
                foreach ($loaders as $loader) {
                    for ($class = new ReflectionObject($loader); false !== $class; $class = $class->getParentClass()) {
                        foreach ($class->getProperties() as $property) {
                            if ($property->getDeclaringClass()->getName() === $class->getName() && !$property->isStatic() && !$property->isReadOnly() && $property->isInitialized($loader) && $property->getValue($loader) instanceof AttributeClassLoader) {
                                try {
                                    $property->setValue($loader, $wrapped($property->getValue($loader)));
                                    // Boundary: leaves the loader unwrapped, because a property typed as one AttributeClassLoader subclass cannot hold the wrapper, and the routes it loads then count as configured, so the gate fails closed for them alone.
                                } catch (TypeError) {
                                }
                            }
                        }
                    }
                }
            }
            $router = $container->get('router');
            if ($router instanceof Router) {
                Closure::bind(static function (Router $router): void {
                    unset($router->collection);
                }, null, Router::class)($router);
            }
            $routes = $router->getRouteCollection();
            $loaded = array_filter($routes->getResources(), static fn (ResourceInterface $resource): bool => $resource instanceof ReflectionClassResource);
            $classes = array_map(static fn (ResourceInterface $resource): string => substr((string) $resource, strlen('reflection.')), array_values($loaded));
            $set = array_filter(array_map(static fn (Route $route): array => $route->getDefaults(), $routes->all()), static fn (array $defaults): bool => array_key_exists('_controller', $defaults));
            $isPair = static fn (mixed $controller): bool => is_array($controller) && 2 === count($controller) && is_string($controller[0] ?? null) && is_string($controller[1] ?? null);
            $unnamed = array_filter($set, static fn (array $defaults): bool => !is_string($defaults['_controller']) && !$isPair($defaults['_controller']));
            $imported = array_filter($routes->all(), static fn (Route $route): bool => isset($produced[$route]));
            $configured = array_map(strval(...), array_keys(array_diff_key($routes->all(), $imported)));
            // Because a config route may take over an imported route's final name with any controller or none, every produced route gone from the collection is answered: as replaced, with the class it was read from, where its final name holds a route no import produced, and as lost where that name holds nothing, or where a configured route's name ends in it, since only a name prefix renames a route and a route displaced inside an import misses the prefixes the import later applies, so the gate fails closed.
            $replaced = [];
            $lost = [];
            $readClasses = [];
            foreach ($produced as $route) {
                [$name, $canonical, $class] = $produced[$route];
                $readClasses[$class] = true;
                if (in_array($route, $imported, true)) {
                    continue;
                }
                $final = $route->getDefault('_canonical_route');
                $finalName = is_string($final) && str_ends_with($final, $canonical) ? substr($final, 0, strlen($final) - strlen($canonical)).$name : null;
                $current = null === $finalName ? null : $routes->get($finalName);
                if (null !== $current && !isset($produced[$current])) {
                    $replaced[$finalName] = $class;
                } elseif (null === $current || array_any($configured, static fn (string $other): bool => strlen($other) > strlen($finalName) && str_ends_with($other, $finalName))) {
                    $lost[$name] = $class;
                }
            }
            // Because an import whose loader builds its own AttributeClassLoader leaves no produced route, a class an attribute load read without one has its routes read again, and each name of them is answered as replaced where a configured route holds it and as lost where nothing does.
            $reader = new AttributeRouteControllerLoader(%3$s);
            foreach (array_diff($classes, array_map(strval(...), array_keys($readClasses))) as $class) {
                foreach ($reader->load($class)->all() as $name => $route) {
                    $current = $routes->get((string) $name);
                    if (null === $current) {
                        $lost[(string) $name] = $class;
                    } elseif (!isset($produced[$current])) {
                        $replaced[(string) $name] = $class;
                    }
                }
            }

            return [['classes' => $classes, 'unnamed' => array_map(strval(...), array_keys($unnamed)), 'imported' => array_map(strval(...), array_keys($imported)), 'replaced' => (object) $replaced, 'lost' => (object) $lost], $container];
        };

        PHP;

    // Because only the booted console resolves every import, environment and closure of the config, the attributes are read there with Symfony's own loader, for the environment the routes were listed in; Symfony calls a controller name that is a function before it looks up a service of that ID, so functions are read first, before loading a class may declare one; a class alias may name an application class under any namespace, so each name is answered with the class it reflects to, and only application classes have their attributes read, and of them only those an attribute import loaded, which Symfony's AttributeClassLoader records as a resource of the route collection, so a config route that copies an attribute nobody imports is told from it, and an abstract class, which no import loads, is answered with no routes; every name is autoloaded before one is read, since loading a later class may declare an earlier name's alias; a numeric route name reaches the loop as an integer key, so it is cast back to the string it is; the router lists each path with its container parameters resolved, so Symfony's own router resolves a path that holds a percent sign, with the parameters of a kernel booted for it, and one it cannot resolve is answered with no path.
    private const string ATTRIBUTES_PART = <<<'PHP'
            $readAttributes = static function (array $imported, array $names, Closure $container): array {
            $bag = null;
            $parameters = static function () use ($container, &$bag): ContainerBag {
                return $bag ??= new ContainerBag($container());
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
                    return new ResolvingRouter($loaders, static fn (): RouteCollection => $routes, [], null, $parameters())->getRouteCollection()->get('route')?->getPath();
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

            return $read;
        };

        PHP;

    // Because one console boot is the slow part of a read, the classes imports loaded and the attributes of the names the listed routes give are read in the same run, after the imports, as a run that lists the routes reads them; the kernel class comes first in the list, then the names to read.
    private const string READ_IMPORTS = self::HOOK_HEAD.self::IMPORTS_PART.self::ATTRIBUTES_PART.<<<'PHP'
            $names = json_decode((string) file_get_contents(%1$s), true, 512, JSON_THROW_ON_ERROR);
            [$answer, $container] = $readImports(array_shift($names));
            $answer['read'] = $readAttributes($answer['classes'], $names, static fn (): object => $container);
            file_put_contents(%2$s, json_encode($answer, JSON_THROW_ON_ERROR));
        });

        PHP;

    // Because a factory may make a service of another class than its listing says, the names that class gives are read once more; the kernel class comes first in the list, then the classes imports loaded, an empty name and the names to read.
    private const string READ_ATTRIBUTES = self::HOOK_HEAD.self::ATTRIBUTES_PART.<<<'PHP'
            $names = json_decode((string) file_get_contents(%1$s), true, 512, JSON_THROW_ON_ERROR);
            $kernelClass = array_shift($names);
            $imported = array_splice($names, 0, array_search('', $names, true));
            array_shift($names);
            $container = static function () use ($kernelClass): object {
                $kernel = new $kernelClass(%3$s, false);
                $kernel->boot();

                return $kernel->getContainer();
            };
            file_put_contents(%2$s, json_encode($readAttributes($imported, $names, $container), JSON_THROW_ON_ERROR));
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
        $loaded = $this->loadedRoutes($routes, $listed, $console);

        if (is_string($loaded)) {
            return self::UNREADABLE.$loaded;
        }

        // Because an object may serialize to a function's name or to two strings, a controller that is neither a string nor a pair of them in PHP is judged as one that names nothing, whatever the console's JSON shows.
        foreach ($loaded['unnamed'] as $name) {
            $routes->get($name)?->setDefault('_controller', null);
        }

        $read = $loaded['read'];

        // Because Symfony calls a function before it looks up a service of the same ID, a service is built only for a route that names no function, so a factory Symfony never calls cannot fail the gate.
        $rule = new RoutesUseTheirAttributes($listed, [], $read['functions'], [], []);
        $named = new RoutesUseTheirAttributes($listed, [], [], [], [])->targetsIn($routes);
        $served = $rule->targetsIn($routes);
        $build = $rule->servicesToBuildIn($routes, $this->servicesIn($listings, 'factory_method', 'factory_function'));
        $unlisted = array_diff($served, array_map(strval(...), array_keys($listed)));
        $classOfService = $this->servedClassesOf([] === $named ? [] : [...$build, '', ...$served, '', ...$unlisted, '', ...array_diff($named, $served)], $listed, $console);

        if (is_string($classOfService)) {
            return 'the controller services that routes name could not be built in the booted console, so the class each serves cannot be told: '.$classOfService;
        }

        if ([] !== array_diff_assoc($classOfService, $listed)) {
            $read = $this->attributeRoutesOf(new RoutesUseTheirAttributes($classOfService, [], $read['functions'], [], [])->namesToReadIn($routes), $loaded['classes'], $console);
        }

        if (is_string($read)) {
            return self::UNREADABLE.$read;
        }

        return [...new RoutesUseTheirAttributes($classOfService, $read['routes'], $read['functions'], $loaded['imported'], $loaded['replaced'])->findingsIn($routes), ...$this->lostRoutes($loaded['lost'])];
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
     * @param array<int|string, string> $listed
     *
     * @return array{classes: list<string>, unnamed: list<string>, imported: list<string>, replaced: array<int|string, string>, lost: array<int|string, string>, read: array{routes: array<mixed>, functions: list<string>}}|string
     */
    private function loadedRoutes(RouteCollection $routes, array $listed, BootedConsole $console): array|string
    {
        // Because a config route may replace an imported one with no controller, which gives no name to read, only a collection without routes needs no look at what the imports produced.
        if (0 === $routes->count()) {
            return ['classes' => [], 'unnamed' => [], 'imported' => [], 'replaced' => [], 'lost' => [], 'read' => ['routes' => [], 'functions' => []]];
        }

        $kernel = $listed['kernel'] ?? null;

        if (null === $kernel) {
            return 'the service list names no kernel class';
        }

        // Because --help describes the command instead of running it, the console loads no routes before the hook does; the names are taken before the routes that name no controller are known, and reading a few more names changes no finding, since such a route is refused whatever it names.
        $answer = $this->answerTo(self::READ_IMPORTS, [$kernel, ...new RoutesUseTheirAttributes($listed, [], [], [], [])->namesToReadIn($routes)], $console, ['--help']);

        if (is_string($answer)) {
            return $answer;
        }

        $classes = $this->stringsIn($answer['classes'] ?? null);
        $unnamed = $this->stringsIn($answer['unnamed'] ?? null);
        $imported = $this->stringsIn($answer['imported'] ?? null);
        $replaced = $this->classesByRouteIn($answer['replaced'] ?? null);
        $lost = $this->classesByRouteIn($answer['lost'] ?? null);
        $read = $this->attributeRoutesIn($answer['read'] ?? null);

        if (is_string($read)) {
            return $read;
        }

        return in_array(null, [$classes, $unnamed, $imported, $replaced, $lost], true) ? 'the answer holds no list of imported classes, of routes that name no controller, of routes the imports produced, of imported routes config replaces or of imported routes whose final name cannot be told' : ['classes' => [$kernel, ...$classes], 'unnamed' => $unnamed, 'imported' => $imported, 'replaced' => $replaced, 'lost' => $lost, 'read' => $read];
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
     * @return array<int|string, string>|null
     */
    private function classesByRouteIn(mixed $answered): ?array
    {
        $classes = is_array($answered) ? array_filter($answered, is_string(...)) : null;

        return $classes === $answered ? $classes : null;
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

        return is_string($answer) ? $answer : $this->attributeRoutesIn($answer);
    }

    /**
     * @return array{routes: array<mixed>, functions: list<string>}|string
     */
    private function attributeRoutesIn(mixed $answer): array|string
    {
        $functions = is_array($answer) ? $this->stringsIn($answer['functions'] ?? null) : null;

        if (null === $functions) {
            return 'the answer holds no list of functions';
        }

        return is_array($answer['routes'] ?? null) ? ['routes' => $answer['routes'], 'functions' => $functions] : 'the answer holds no routes';
    }

    /**
     * @param list<string> $names
     * @param list<string> $arguments
     *
     * @return array<mixed>|string
     */
    private function answerTo(string $hook, array $names, BootedConsole $console, array $arguments = []): array|string
    {
        $answer = $console->answerAtShutdown($hook, $names, $arguments);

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

    /**
     * @param array<int|string, string> $lost
     *
     * @return list<string>
     */
    private function lostRoutes(array $lost): array
    {
        return array_map(static fn (string $class, int|string $name): string => sprintf('Route "%s" of %s that an attribute import loaded is gone from the routes under a name the gate cannot tell, so a config route may replace it: remove the route of that name from config, or the import prefix that renames it.', $name, $class), $lost, array_keys($lost));
    }
}
