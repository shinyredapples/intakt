<?php

declare(strict_types=1);

namespace Intakt\Gates;

use Intakt\Gates\Registration\CommandsRegisteredByAttribute;
use Intakt\Gates\Routing\RouteNamesFollowUseCases;
use Intakt\Gates\Routing\RoutesUseTheirAttributes;
use Symfony\Component\Routing\RouteCollection;

final readonly class RegistrationGate implements RunsTheChangesCode
{
    // Because a PHP route file may declare a function or class, which a second load in one process would declare again, the classes attribute imports loaded are read in a run whose command loads no routes, so this hook's load is the only one unless the kernel's own boot loads them first; because the console's JSON turns an object into whatever it serializes to, a controller's type is judged here, on the value Symfony serves, without calling anything of it, and the answer carries route names and the route listing alone.
    private const string READ_IMPORTS = <<<'PHP'
        <?php

        use Symfony\Bundle\FrameworkBundle\Console\Descriptor\JsonDescriptor;
        use Symfony\Component\Config\Loader\LoaderInterface;
        use Symfony\Component\Config\Loader\LoaderResolver;
        use Symfony\Component\Config\Resource\ReflectionClassResource;
        use Symfony\Component\Config\Resource\ResourceInterface;
        use Symfony\Component\Console\Output\BufferedOutput;
        use Symfony\Component\Routing\DependencyInjection\Router;
        use Symfony\Component\Routing\Loader\AttributeClassLoader;
        use Symfony\Component\Routing\Loader\AttributeFileLoader;
        use Symfony\Component\Routing\Route;
        use Symfony\Component\Routing\RouteCollection;
        use Symfony\Component\Routing\Router as BaseRouter;

        register_shutdown_function(static function (): void {
            [$kernelClass] = json_decode((string) file_get_contents(%1$s), true, 512, JSON_THROW_ON_ERROR);
            $kernel = new $kernelClass(%3$s, false);
            $kernel->boot();
            $router = $kernel->getContainer()->get('router');
            $loads = null;
            $booted = null;
            // Because config or an import's defaults may set _canonical_route to any value, the marker the wrapped loads write carries a token of this run, and a value that no longer ends with it was not written by the hook.
            $token = 'intakt-gate-'.bin2hex(random_bytes(8)).'-';
            // Because a config route under an attribute route's name replaces it whatever it repeats or changes, the attribute loaders are wrapped after the kernel's own untouched boot and record each load.
            if ($router instanceof BaseRouter) {
                $held = new ReflectionProperty(BaseRouter::class, 'collection');
                $booted = $held->isInitialized($router) ? $held->getValue($router) : null;
                $loads = new ArrayObject();
                $wrappers = new SplObjectStorage();
                // Because a subclass may merge any route into what it returns, and an application may declare a class under any namespace or an anonymous one under its parent's name, only a named attribute loader whose class a file of Symfony's installed routing package declares is wrapped; another one records nothing, so its routes count as configured.
                $shipped = new ReflectionClass(AttributeClassLoader::class)->getFileName();
                $shipped = false === $shipped ? false : realpath($shipped);
                $package = false === $shipped ? null : dirname($shipped, 2).DIRECTORY_SEPARATOR;
                $wrap = static function (AttributeClassLoader $inner) use ($loads, $wrappers, $package, $token): AttributeClassLoader {
                    $class = new ReflectionClass($inner);
                    $declared = false === $class->getFileName() ? false : realpath($class->getFileName());
                    if (null === $package || false === $declared || !str_starts_with($declared, $package) || $class->isAnonymous()) {
                        return $inner;
                    }
                    $wrappers[$inner] ??= new class($inner, $loads, $token) extends AttributeClassLoader {
                        public function __construct(private readonly AttributeClassLoader $inner, private readonly ArrayObject $loads, private readonly string $token)
                        {
                            parent::__construct();
                        }

                        public function load(mixed $class, ?string $type = null): RouteCollection
                        {
                            $routes = $this->inner->load($class, $type);
                            [$canonical, $had] = [[], []];
                            foreach ($routes->all() as $name => $route) {
                                $canonical[$name] = $route->getDefault('_canonical_route');
                                $had[$name] = array_key_exists('_canonical_route', $route->getDefaults());
                                if (!is_string($canonical[$name])) {
                                    $route->setDefault('_canonical_route', $this->token.$name);
                                }
                            }
                            $this->loads[] = ['routes' => $routes->all(), 'canonical' => $canonical, 'had' => $had, 'resources' => $routes->getResources()];

                            return $routes;
                        }

                        public function supports(mixed $resource, ?string $type = null): bool
                        {
                            return $this->inner->supports($resource, $type);
                        }

                        protected function configureRoute(Route $route, ReflectionClass $class, ReflectionMethod $method, object $attr): void
                        {
                        }
                    };

                    return $wrappers[$inner];
                };
                // Because Symfony's own router and the routing component's router reach their loaders in different places, every resolver behind the router's loader and the container's routing loader is wrapped; one the router never uses records nothing, so its routes count as configured.
                $routingLoaders = $kernel->getContainer()->has('routing.loader') ? [$kernel->getContainer()->get('routing.loader')] : [];
                if ($router instanceof Router) {
                    $routingLoaders[] = new ReflectionProperty(Router::class, 'container')->getValue($router)->get('routing.loader');
                }
                $ownLoader = new ReflectionProperty(BaseRouter::class, 'loader');
                if ($ownLoader->isInitialized($router)) {
                    $routingLoaders[] = $ownLoader->getValue($router);
                }
                $resolvers = new SplObjectStorage();
                foreach ($routingLoaders as $routingLoader) {
                    try {
                        $resolver = $routingLoader instanceof LoaderInterface ? $routingLoader->getResolver() : null;
                    } catch (LogicException) {
                        $resolver = null;
                    }
                    if ($resolver instanceof LoaderResolver) {
                        $resolvers->offsetSet($resolver);
                    }
                }
                $classLoader = new ReflectionProperty(AttributeFileLoader::class, 'loader');
                foreach ($resolvers as $resolver) {
                    $wrapped = array_map(static function (object $loader) use ($wrap, $classLoader): object {
                        if ($loader instanceof AttributeFileLoader) {
                            $classLoader->setValue($loader, $wrap($classLoader->getValue($loader)));
                        }

                        return $loader instanceof AttributeClassLoader ? $wrap($loader) : $loader;
                    }, $resolver->getLoaders());
                    new ReflectionProperty(LoaderResolver::class, 'loaders')->setValue($resolver, $wrapped);
                }
                // Because a collection the kernel's boot loaded went past no wrapped loader, it is dropped so the router loads the routes once more through the wrapped ones, and kept to be compared.
                if (null !== $booted) {
                    (function (): void {
                        unset($this->collection);
                    })->call($router);
                }
            }
            $routes = $router->getRouteCollection();
            // Because Symfony prefixes the _canonical_route default of every route a name prefix renames, and a route displaced from its collection is renamed no more, the wrapped loads set it on each route that had no name there, so it tells the name each recorded route had when the last prefix reached it; before any route is compared or listed it is put back as the attribute declared it, removed or holding the value it held.
            $lastNames = new SplObjectStorage();
            foreach (null === $loads ? [] : $loads->getArrayCopy() as $load) {
                foreach ($load['routes'] as $name => $route) {
                    [$first, $last] = [$load['canonical'][$name], $route->getDefault('_canonical_route')];
                    // Because only a marker the hook wrote tells the name a route had, a _canonical_route the attribute declared, or one config or import defaults overwrote, leaves that name unknown, and a displaced route of it counts as lost.
                    $start = $token.$name;
                    $ours = !is_string($first) && is_string($last) && str_ends_with($last, $start);
                    $lastNames[$route] = $ours ? substr($last, 0, strlen($last) - strlen($start)).$name : null;
                    if ($ours) {
                        $defaults = $route->getDefaults();
                        unset($defaults['_canonical_route']);
                        $route->setDefaults($load['had'][$name] ? $defaults + ['_canonical_route' => $first] : $defaults);
                    }
                }
            }
            $classOf = static fn (array $resources): array => array_values(array_unique(array_map(static fn (ResourceInterface $resource): string => substr((string) $resource, strlen('reflection.')), array_values(array_filter($resources, static fn (ResourceInterface $resource): bool => $resource instanceof ReflectionClassResource)))));
            // Because the router serves the collection the kernel's boot loaded, its class resources are the final ones, so a class only that first load imported reached no wrapped loader and is answered as unobserved.
            $final = $classOf(($booted ?? $routes)->getResources());
            // Because an import that reaches no wrapped loader leaves its routes and its class unrecorded, they count as configured, and because a loader may drop a class resource main needs, only a class both a wrapped load and the final collection hold verifies routes; a router that is no routing component's keeps the collection's own resources and answers no replacement.
            $classes = null === $loads ? $final : array_values(array_intersect($final, $classOf(array_merge([], ...array_column($loads->getArrayCopy(), 'resources')))));
            // Because a config route may replace a route an attribute load past the wrapped loaders produced, under a name no wrapped load recorded, such a load is answered so the gate fails closed.
            $unobserved = null === $loads ? [] : array_values(array_diff($final, $classes));
            // Because the recorded route objects are held until the end, no discarded route's ID is reused, and because an import moves a route object into its parent and prefixes its name without copying it, a recorded route the router serves is found by identity under its final name, after every import applied its name prefix.
            $recorded = new SplObjectStorage();
            foreach (null === $loads ? [] : array_column($loads->getArrayCopy(), 'routes') as $loadedRoutes) {
                array_map($recorded->offsetSet(...), array_values($loadedRoutes));
            }
            [$finalNames, $servedCount] = [new SplObjectStorage(), new SplObjectStorage()];
            foreach ($routes->all() as $name => $route) {
                $finalNames[$route] = (string) $name;
                $servedCount[$route] = ($servedCount[$route] ?? 0) + 1;
            }
            $isConfigured = static fn (?Route $route): bool => null !== $route && !$recorded->offsetExists($route);
            [$replaced, $lost, $attributeNames, $byOwnName, $servedAs] = [[], [], [], [], []];
            foreach (null === $loads ? [] : array_column($loads->getArrayCopy(), 'routes') as $loadedRoutes) {
                foreach ($loadedRoutes as $name => $route) {
                    $byOwnName[(string) $name][] = $route;
                    if ($finalNames->offsetExists($route)) {
                        $servedAs[(string) $name][] = $finalNames[$route];
                    }
                }
            }
            foreach (null === $loads ? [] : array_column($loads->getArrayCopy(), 'routes') as $loadedRoutes) {
                [$prefixes, $displaced] = [[], []];
                foreach ($loadedRoutes as $name => $route) {
                    if (!$finalNames->offsetExists($route)) {
                        $displaced[(string) $name] = $lastNames[$route];
                        continue;
                    }
                    $attributeNames[$finalNames[$route]] = true;
                    // Because a name prefix renames the hook's marker along with the route and nothing else renames a served route, a route served under another name than its marker tells was added once more under a second name, and a configured route under the name it was registered under replaced it there.
                    $at = $lastNames[$route];
                    if (null !== $at && $at !== $finalNames[$route]) {
                        $attributeNames[$at] = true;
                        if ($isConfigured($routes->get($at))) {
                            $replaced[$at] = true;
                        }
                    }
                    // Because a route whose marker the attribute declared or import defaults overwrote may also have been added under a second name, and only name prefixes, which end each name with the one it was loaded under, rename a route, a configured route under any name that ends with that one may hold the slot it was registered under, so the slot is unknown and the gate fails closed.
                    if (null === $at) {
                        foreach (array_keys($routes->all()) as $other) {
                            if ((string) $other !== $finalNames[$route] && str_ends_with((string) $other, (string) $name) && $isConfigured($routes->get((string) $other))) {
                                $lost[(string) $other] = true;
                            }
                        }
                    }
                    // Because a route added once more under a second name is served under both and the later one is the one the identity index keeps, its prefix is read from the name its hook-written marker tells, and with no such marker from its only served name; one served under several names without that marker leaves the prefix unknown.
                    $own = $at ?? (1 === ($servedCount[$route] ?? 0) ? $finalNames[$route] : null);
                    $prefixes[] = null !== $own && str_ends_with($own, (string) $name) ? substr($own, 0, strlen($own) - strlen((string) $name)) : null;
                }
                // Because the route that displaces another takes its key in the same collection, and from then on gets every name prefix its served siblings get, a displaced route's slot is its name when displaced under the prefixes its siblings got later, known only when they all carry the same prefix that ends with the one it had.
                $prefix = [] !== $prefixes && !in_array(null, $prefixes, true) && 1 === count(array_unique($prefixes)) ? $prefixes[0] : null;
                foreach ($displaced as $name => $at) {
                    $had = null === $at ? null : substr($at, 0, strlen($at) - strlen((string) $name));
                    if (null === $at || null === $had || ([] !== $prefixes && (null === $prefix || !str_ends_with($prefix, $had)))) {
                        $lost[$at ?? $name] = true;
                        continue;
                    }
                    if (null !== $prefix) {
                        $slot = substr($prefix, 0, strlen($prefix) - strlen($had)).$at;
                        $attributeNames[$slot] = true;
                        if ($isConfigured($routes->get($slot))) {
                            $replaced[$slot] = true;
                        }
                        continue;
                    }
                    // Because a route that displaces another may be an attribute route of a later load whose collection a name prefix then renamed, a configured route under the name it had is then no proven replacement and may still be one, so the slot is unknown and the gate fails closed.
                    if ($isConfigured($routes->get($at))) {
                        if (array_any($servedAs[$name] ?? [], static fn (string $served): bool => $served !== $at && str_ends_with($served, $at))) {
                            $lost[$at] = true;
                        } else {
                            $replaced[$at] = true;
                        }
                        continue;
                    }
                    // Because a route displaced inside an import never gets that import's later name prefix, and none of its siblings is left to show it, its slot may be any name that ends with the one it had, so a configured route under such a name leaves the slot unknown and the gate fails closed.
                    if (array_any(array_keys($routes->all()), static fn (int|string $final): bool => str_ends_with((string) $final, $at) && $isConfigured($routes->get((string) $final)))) {
                        $lost[$at] = true;
                    }
                }
            }
            // Because the boot's first load went past every wrapped loader, a route it held under the final name of an attribute route is a replacement unless it equals in every value, its priority among them, the attribute route the reload kept, whatever controller it names or none; an exact repeat only that load registered serves what the attribute route serves, and objects compare by identity.
            $valuesOf = static function (Route $route, ?int $priority): array {
                [$defaults, $requirements, $options] = [$route->getDefaults(), $route->getRequirements(), $route->getOptions()];
                ksort($defaults);
                ksort($requirements);
                ksort($options);

                return [$route->getPath(), $route->getHost(), $defaults, $requirements, $options, $route->getSchemes(), $route->getMethods(), $route->getCondition(), $priority ?? 0];
            };
            foreach (null === $booted ? [] : $booted->all() as $name => $route) {
                $attribute = $routes->get((string) $name);
                if (isset($attributeNames[(string) $name]) && (null === $attribute || !$recorded->offsetExists($attribute) || $valuesOf($route, $booted->getPriority((string) $name)) !== $valuesOf($attribute, $routes->getPriority((string) $name)))) {
                    $replaced[(string) $name] = true;
                }
            }
            // Because the boot's first load may have renamed attribute routes with a name prefix the reload never applies, even from the same files, a route of that load under a name that ends with an attribute route's own name is answered as lost, and the gate fails closed, unless the reload holds an attribute route under that name, or it equals in every value an attribute route of that own name, which serves what that route serves; an equal configured route on the reload proves nothing, since the first load may have imported an attribute route under that name that the reload never imports.
            foreach (null === $booted ? [] : $booted->all() as $name => $route) {
                $name = (string) $name;
                $reloaded = $routes->get($name);
                if (isset($attributeNames[$name]) || ($reloaded instanceof Route && $recorded->offsetExists($reloaded))) {
                    continue;
                }
                $owns = array_values(array_filter(array_map(strval(...), array_keys($byOwnName)), static fn (string $own): bool => str_ends_with($name, $own)));
                $renamed = array_any(array_merge([], ...array_map(static fn (string $own): array => $byOwnName[$own], $owns)), static fn (Route $attribute): bool => $valuesOf($route, null) === $valuesOf($attribute, null));
                if ([] !== $owns && !$renamed) {
                    $lost[$name] = true;
                }
            }
            // Because a boot that served an attribute route under another name than the reload gives it registered different routes than the reload, whose routes under that name may replace it unseen even when the reload repeats them, an attribute route the boot's first load holds no route under its final name for is answered as lost.
            foreach (null === $booted ? [] : array_keys($attributeNames) as $name) {
                if (null === $booted->get((string) $name)) {
                    $lost[(string) $name] = true;
                }
            }
            $set = array_filter(array_map(static fn (Route $route): array => $route->getDefaults(), ($booted ?? $routes)->all()), static fn (array $defaults): bool => array_key_exists('_controller', $defaults));
            $isPair = static fn (mixed $controller): bool => is_array($controller) && 2 === count($controller) && is_string($controller[0] ?? null) && is_string($controller[1] ?? null);
            $unnamed = array_filter($set, static fn (array $defaults): bool => !is_string($defaults['_controller']) && !$isPair($defaults['_controller']));
            // Because this run already holds the collection the router serves, it lists the routes the way debug:router does, so the gate needs no run of its own for them; because an object may serialize to a function's name or to two strings, a controller that is neither a string nor a pair of them is listed as null, which the rule judges as one that names nothing, and no such object of the change is serialized; a listing that is no JSON is answered alone, since its names cannot be encoded either.
            $served = new RouteCollection();
            foreach (($booted ?? $routes)->all() as $name => $route) {
                $served->add((string) $name, isset($unnamed[$name]) ? clone($route)->setDefault('_controller', null) : $route);
            }
            $listing = new BufferedOutput();
            new JsonDescriptor()->describe($listing, $served);
            $listed = $listing->fetch();
            file_put_contents(%2$s, json_encode(json_validate($listed) ? ['listing' => $listed, 'classes' => $classes, 'replaced' => array_map(strval(...), array_keys($replaced)), 'lost' => array_map(strval(...), array_keys($lost)), 'unobserved' => $unobserved] : ['listing' => $listed], JSON_THROW_ON_ERROR));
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
        $listings = $console->containerListing();

        if (is_string($listings)) {
            return $listings;
        }

        $listed = RouteNamesFollowUseCases::classOfServiceFrom(...$listings);

        if (null === $listed) {
            return 'debug:container printed no service list in JSON, so controllers named by service ID cannot be read';
        }

        // Because a synthetic service is whatever object is set at run time, its declared class says nothing and it stands for no name; only the kernel is known to be the class listed.
        $listed = array_diff_key(array_fill_keys($this->servicesIn($listings, 'synthetic'), ''), ['kernel' => '']) + $listed;
        $loaded = $this->loadedRoutes($listed, $console);

        if (is_string($loaded)) {
            return $loaded;
        }

        return $this->judged($loaded, $listings, $console);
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
     * @return array{routes: RouteCollection, listed: array<int|string, string>, classes: list<string>, replaced: list<string>, lost: list<string>, unobserved: list<string>}|string
     */
    private function loadedRoutes(array $listed, BootedConsole $console): array|string
    {
        $kernel = $listed['kernel'] ?? null;

        if (null === $kernel) {
            return self::UNREADABLE.'the service list names no kernel class';
        }

        // Because --help describes the command instead of running it, the console loads no routes before the hook does; the hook lists the routes too, so a config route that replaces an attribute route is judged whatever controller it names or none, at no cost of another boot.
        $answer = $console->answerAtShutdown(self::READ_IMPORTS, [$kernel], ['--help']);

        if (is_string($answer)) {
            return self::UNREADABLE.$answer;
        }

        $routes = $console->routesListedIn(is_string($answer->listing ?? null) ? $answer->listing : '');

        if (is_string($routes)) {
            return $routes;
        }

        $classes = $this->stringsIn($answer->classes ?? null);
        $replaced = $this->stringsIn($answer->replaced ?? null);
        $lost = $this->stringsIn($answer->lost ?? null);
        $unobserved = $this->stringsIn($answer->unobserved ?? null);

        return in_array(null, [$classes, $replaced, $lost, $unobserved], true) ? self::UNREADABLE.'the answer holds no list of imported classes, of config routes that replace an attribute route, of attribute routes whose replacement has no known name or of attribute loads the gate did not watch' : ['routes' => $routes, 'listed' => $listed, 'classes' => [$kernel, ...$classes], 'replaced' => $replaced, 'lost' => $lost, 'unobserved' => $unobserved];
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
     * @param array{routes: RouteCollection, listed: array<int|string, string>, classes: list<string>, replaced: list<string>, lost: list<string>, unobserved: list<string>} $loaded
     * @param list<array<mixed>>                                                                                                                                             $listings
     *
     * @return list<string>|string
     */
    private function judged(array $loaded, array $listings, BootedConsole $console): array|string
    {
        ['routes' => $routes, 'listed' => $listed] = $loaded;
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

        $unobserved = array_map(static fn (string $class): string => sprintf('Routes of %s were loaded past the attribute loaders the gate watches, so a config route that replaces one of them cannot be told apart: import the class with the "attribute" type.', $class), $loaded['unobserved']);

        // Because a displaced attribute route whose slot has no known name leaves no route to name, it is refused under its own name.
        $lost = array_map(static fn (string $name): string => sprintf('Attribute route "%s" was replaced, and the gate cannot tell the final name of the route in its place, so that route cannot be judged: a route registered in config may not replace one an attribute import loaded. Remove the route from config, or give it a name of its own and declare #[Route] on its controller method.', $name), $loaded['lost']);

        return [...new RoutesUseTheirAttributes($classOfService, $read['routes'], $read['functions'], $loaded['replaced'])->findingsIn($routes), ...$lost, ...$unobserved];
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
