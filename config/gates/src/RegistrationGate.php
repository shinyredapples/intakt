<?php

declare(strict_types=1);

namespace Intakt\Gates;

use Intakt\Gates\Registration\CommandsRegisteredByAttribute;
use Intakt\Gates\Routing\RouteNamesFollowUseCases;
use Intakt\Gates\Routing\RoutesTheHookLoaded;
use Intakt\Gates\Routing\RoutesUseTheirAttributes;
use Symfony\Component\Routing\RouteCollection;

final readonly class RegistrationGate implements RunsTheChangesCode
{
    // Because a PHP route file may declare a function or class, which a second load in one process would declare again, the classes attribute imports loaded are read in a run whose command loads no routes, so this hook's load is the only one unless the kernel's own boot() already loaded them; because preBoot() would change the state boot() sees, the kernel boots untouched and only then is every AttributeClassLoader the router reaches wrapped in one that records the classes and the Route objects each load gives, so an import that reaches no wrapped loader counts as configured; because a config route under the name of an attribute route is a new object, also when it repeats every property, while a prefix changes the loaded objects themselves, the answer names each route with a controller whose object no attribute load gave under its name; because what this hook records comes from a later load than the one the console lists, it answers the path, host and defaults of each route it loaded too, an object only as a mark, since serializing it may call anything; because the console boots its own kernel before this hook runs, a boot() that loads the routes has made the first load there, so the hook works on that kernel when bin/console holds it or its application in a global variable, as Symfony Runtime does, and boots one of its own otherwise, whose boot must then load no routes; because a reload after a boot that loaded the routes may leave out a route only the first load registered, the reload is compared here with the collection the boot serves, in the names, their order and every value of each route, an object by its class alone and never with a string, and the answer says whether they are the same; because the console's JSON turns an object into whatever it serializes to, a controller's type is judged here, on the collection Symfony serves, without calling anything of it, and the answer carries route names alone.
    private const string READ_IMPORTS = <<<'PHP'
        <?php

        use Symfony\Bundle\FrameworkBundle\Console\Application;
        use Symfony\Component\Config\Loader\LoaderResolver;
        use Symfony\Component\Config\Loader\LoaderResolverInterface;
        use Symfony\Component\Config\Resource\ReflectionClassResource;
        use Symfony\Component\Config\Resource\ResourceInterface;
        use Symfony\Component\HttpKernel\KernelInterface;
        use Symfony\Component\Routing\Loader\AttributeClassLoader;
        use Symfony\Component\Routing\Loader\AttributeFileLoader;
        use Symfony\Component\Routing\Route;
        use Symfony\Component\Routing\RouteCollection;
        use Symfony\Component\Routing\Router;

        register_shutdown_function(static function (): void {
            [$kernelClass] = json_decode((string) file_get_contents(%1$s), true, 512, JSON_THROW_ON_ERROR);
            $held = array_map(static fn (mixed $global): mixed => $global instanceof Application ? $global->getKernel() : $global, array_values($GLOBALS));
            $kernel = array_find($held, static fn (mixed $global): bool => $global instanceof $kernelClass && $global instanceof KernelInterface && %3$s === $global->getEnvironment());
            $firstLoadSeen = null !== $kernel;
            $kernel ??= new $kernelClass(%3$s, false);
            if (!$firstLoadSeen) {
                $kernel->boot();
            }
            $container = $kernel->getContainer();
            $router = $container->get('router');
            $loader = $container->get('routing.loader');
            $made = [];
            $classes = [];
            $record = static function (RouteCollection $routes) use (&$made, &$classes): RouteCollection {
                foreach ($routes->all() as $name => $route) {
                    $made[$name][] = $route;
                }
                $loaded = array_filter($routes->getResources(), static fn (ResourceInterface $resource): bool => $resource instanceof ReflectionClassResource);
                array_push($classes, ...array_map(static fn (ResourceInterface $resource): string => substr((string) $resource, strlen('reflection.')), array_values($loaded)));

                return $routes;
            };
            $wrappers = new SplObjectStorage();
            $wrapped = static function (AttributeClassLoader $inner) use ($record, $wrappers): AttributeClassLoader {
                $wrappers[$inner] ??= new class($inner, $record) extends AttributeClassLoader {
                    public function __construct(private readonly AttributeClassLoader $inner, private readonly Closure $record)
                    {
                    }

                    public function load(mixed $class, ?string $type = null): RouteCollection
                    {
                        return ($this->record)($this->inner->load($class, $type));
                    }

                    public function supports(mixed $resource, ?string $type = null): bool
                    {
                        return $this->inner->supports($resource, $type);
                    }

                    public function getResolver(): LoaderResolverInterface
                    {
                        return $this->inner->getResolver();
                    }

                    public function setResolver(LoaderResolverInterface $resolver): void
                    {
                        $this->inner->setResolver($resolver);
                    }

                    protected function configureRoute(Route $route, ReflectionClass $class, ReflectionMethod $method, object $attr): void
                    {
                    }
                };

                return $wrappers[$inner];
            };
            $resolver = $loader->getResolver();
            $loaders = [];
            foreach ($resolver->getLoaders() as $each) {
                if ($each instanceof AttributeFileLoader) {
                    $held = new ReflectionProperty(AttributeFileLoader::class, 'loader');
                    $held->setValue($each, $wrapped($held->getValue($each)));
                }
                $loaders[] = $each instanceof AttributeClassLoader ? $wrapped($each) : $each;
            }
            new ReflectionProperty(LoaderResolver::class, 'loaders')->setValue($resolver, $loaders);
            $bootLoaded = new ReflectionProperty(Router::class, 'collection')->isInitialized($router);
            $routes = $router->getRouteCollection();
            $final = $bootLoaded ? $loader->load(new ReflectionProperty(Router::class, 'resource')->getValue($router), $router->getOption('resource_type')) : $routes;
            if ($bootLoaded && method_exists($router, 'resolveParameters')) {
                new ReflectionMethod($router, 'resolveParameters')->invoke($router, $final);
            }
            $same = static function (mixed $served, mixed $reloaded) use (&$same): bool {
                if (is_object($served) || is_object($reloaded)) {
                    return $served === $reloaded || (is_object($served) && is_object($reloaded) && !$served instanceof UnitEnum && get_class($served) === get_class($reloaded));
                }
                if (!is_array($served) || !is_array($reloaded)) {
                    return $served === $reloaded;
                }

                return array_keys($served) === array_keys($reloaded) && array_all($served, static fn (mixed $value, int|string $key): bool => $same($value, $reloaded[$key]));
            };
            $values = static fn (Route $route): array => [$route->getPath(), $route->getHost(), $route->getSchemes(), $route->getMethods(), $route->getRequirements(), $route->getOptions(), $route->getCondition(), $route->getDefaults()];
            $reload = $bootLoaded && !$firstLoadSeen ? 'unseen' : ($same(array_map($values, $routes->all()), array_map($values, $final->all())) ? 'same' : 'differs');
            $replaced = array_filter($final->all(), static fn (Route $route, int|string $name): bool => $route->hasDefault('_controller') && isset($made[$name]) && !in_array($route, $made[$name], true), ARRAY_FILTER_USE_BOTH);
            $set = array_filter(array_map(static fn (Route $route): array => $route->getDefaults(), $routes->all()), static fn (array $defaults): bool => array_key_exists('_controller', $defaults));
            $isPair = static fn (mixed $controller): bool => is_array($controller) && 2 === count($controller) && is_string($controller[0] ?? null) && is_string($controller[1] ?? null);
            $unnamed = array_filter($set, static fn (array $defaults): bool => !is_string($defaults['_controller']) && !$isPair($defaults['_controller']));
            $plain = static function (mixed $value) use (&$plain): mixed {
                return is_object($value) ? OBJECT_MARK : (is_array($value) ? array_map($plain, $value) : $value);
            };
            $listing = array_map(static fn (Route $route): array => [$route->getPath(), $route->getHost(), $plain($route->getDefaults())], $final->all());
            file_put_contents(%2$s, json_encode(['classes' => array_values(array_unique($classes)), 'unnamed' => array_map(strval(...), array_keys($unnamed)), 'replaced' => array_map(strval(...), array_keys($replaced)), 'reload' => $reload, 'listing' => json_encode($listing, JSON_THROW_ON_ERROR)], JSON_THROW_ON_ERROR));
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

    private const string FIRST_LOAD_UNSEEN = 'the kernel\'s boot() loaded the routes in the console\'s own kernel, which bin/console keeps in no global variable, so the routes it serves cannot be compared with a second load: keep the kernel or the console application in a variable of bin/console, as Symfony Runtime does, or load no routes in boot()';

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

        return new RoutesUseTheirAttributes($classOfService, $read['routes'], $read['functions'], $loaded['replaced'])->findingsIn($routes);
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
     * @return array{classes: list<string>, unnamed: list<string>, replaced: list<string>}|string
     */
    private function loadedRoutes(RouteCollection $routes, array $listed, BootedConsole $console): array|string
    {
        // Because every route the console's JSON does not already refuse gives a name to read, routes that give none need no look at their real values.
        if ([] === new RoutesUseTheirAttributes($listed, [], [])->namesToReadIn($routes)) {
            return ['classes' => [], 'unnamed' => [], 'replaced' => []];
        }

        $kernel = $listed['kernel'] ?? null;

        if (null === $kernel) {
            return 'the service list names no kernel class';
        }

        // Because --help describes the command instead of running it, the console loads no routes before the hook does.
        $answer = $console->answerAtShutdown(str_replace('OBJECT_MARK', var_export(RoutesTheHookLoaded::OBJECT, true), self::READ_IMPORTS), [$kernel], ['--help']);

        if (is_string($answer)) {
            return $answer;
        }

        // Because the classes and replacements are recorded on a later load than the one the listed routes come from, a load that gives other routes (a PHP file required once, a branch on a static) fails closed.
        if (!new RoutesTheHookLoaded($answer->listing ?? null)->areThoseListedIn($routes)) {
            return 'the routes the hook loaded differ from the routes the console lists, so which of them attribute imports loaded cannot be told';
        }

        // Because the classes and replacements of a reload say nothing about a route only the boot's load registered, a reload that differs from the served collection in any value of any route fails closed, and so does a boot whose load the hook cannot see; the hook compares them itself, where the real values are.
        $reload = $answer->reload ?? null;

        if ('unseen' === $reload) {
            return self::FIRST_LOAD_UNSEEN;
        }

        if ('same' !== $reload) {
            return 'the routes a second load gives differ from the routes the kernel\'s boot() loaded, so which of the served routes attribute imports loaded cannot be told';
        }

        $classes = $this->stringsIn($answer->classes ?? null);
        $unnamed = $this->stringsIn($answer->unnamed ?? null);
        $replaced = $this->stringsIn($answer->replaced ?? null);

        return in_array(null, [$classes, $unnamed, $replaced], true) ? 'the answer holds no list of imported classes, of routes that name no controller or of routes that replace an attribute route' : ['classes' => [$kernel, ...$classes], 'unnamed' => $unnamed, 'replaced' => $replaced];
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
