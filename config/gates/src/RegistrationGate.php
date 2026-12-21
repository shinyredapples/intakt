<?php

declare(strict_types=1);

namespace Intakt\Gates;

use Intakt\Gates\Registration\CommandsRegisteredByAttribute;
use Intakt\Gates\Routing\RouteLoads;
use Intakt\Gates\Routing\RouteNamesFollowUseCases;
use Intakt\Gates\Routing\RoutesUseTheirAttributes;
use Symfony\Component\Routing\RouteCollection;

final readonly class RegistrationGate implements RunsTheChangesCode
{
    // Because a PHP route file may declare a function or class, which a second load in one process would declare again, the classes attribute imports loaded are read in a run whose command loads no routes, so this hook's load is the only one unless the kernel's own boot loads them first; because the console's JSON turns an object into whatever it serializes to, a controller's type is judged here, on the value Symfony serves, without calling anything of it, and the answer carries route names alone besides the listing of the served routes.
    private const string READ_IMPORTS = <<<'PHP'
        <?php

        use Symfony\Component\Config\Loader\LoaderInterface;
        use Symfony\Component\Config\Loader\LoaderResolver;
        use Symfony\Component\Config\Resource\ReflectionClassResource;
        use Symfony\Component\Config\Resource\ResourceInterface;
        use Symfony\Component\Routing\Alias;
        use Symfony\Component\Routing\DependencyInjection\Router;
        use Symfony\Component\Routing\Loader\AttributeClassLoader;
        use Symfony\Component\Routing\Loader\AttributeFileLoader;
        use Symfony\Component\Routing\Route;
        use Symfony\Component\Routing\RouteCollection;
        use Symfony\Component\Routing\Router as BaseRouter;

        register_shutdown_function(static function (): void {
            $names = json_decode((string) file_get_contents(%1$s), true, 512, JSON_THROW_ON_ERROR);
            [$kernelClass] = $names;
            $follow = 'follow' === ($names[1] ?? null);
            $kernel = new $kernelClass(%3$s, false);
            $kernel->boot();
            $router = $kernel->getContainer()->get('router');
            $loads = null;
            $booted = null;
            $mark = null;
            $exposed = null;
            // Because a config route under an attribute route's name replaces it whatever it repeats or changes, the attribute loaders are wrapped after the kernel's own untouched boot and record each load.
            if ($router instanceof BaseRouter) {
                $held = new ReflectionProperty(BaseRouter::class, 'collection');
                $booted = $held->isInitialized($router) ? $held->getValue($router) : null;
                $loads = new ArrayObject();
                $wrappers = new SplObjectStorage();
                // Because config can set any route name, default or alias but cannot know a value drawn for this run alone, the aliases the wrapper adds are told from every other one by it.
                $mark = "\0".bin2hex(random_bytes(16)).':';
                // Because a subclass may merge any route into what it returns, and an application may declare a class under any namespace or an anonymous one under its parent's name, only a named attribute loader whose class a file of Symfony's installed routing package declares is wrapped; another one records nothing, so its routes count as configured.
                $shipped = new ReflectionClass(AttributeClassLoader::class)->getFileName();
                $shipped = false === $shipped ? false : realpath($shipped);
                $package = false === $shipped ? null : dirname($shipped, 2).DIRECTORY_SEPARATOR;
                $exposed = new ArrayObject();
                // Because PHP tells a copy of an object only to the __clone() of the copy's own class, a Route subclass is the only way to see a loader copy a route; since config may tell the subclass from Route, it is used only in the following load, which the gate runs beside a plain one.
                $followed = !$follow ? null : new class('/') extends Route {
                    private ?int $load = null;
                    private ?ArrayObject $exposed = null;

                    public function followAs(int $load, ArrayObject $exposed): void
                    {
                        [$this->load, $this->exposed] = [$load, $exposed];
                    }

                    public function __clone(): void
                    {
                        if (null !== $this->load && null !== $this->exposed) {
                            $this->exposed[$this->load] = true;
                        }
                    }
                };
                $wrap = static function (AttributeClassLoader $inner) use ($loads, $wrappers, $package, $mark, $followed, $exposed): AttributeClassLoader {
                    $class = new ReflectionClass($inner);
                    $declared = false === $class->getFileName() ? false : realpath($class->getFileName());
                    if (null === $package || false === $declared || !str_starts_with($declared, $package) || $class->isAnonymous()) {
                        return $inner;
                    }
                    $wrappers[$inner] ??= new class($inner, $loads, $mark, $followed, $exposed) extends AttributeClassLoader {
                        public function __construct(private readonly AttributeClassLoader $inner, private readonly ArrayObject $loads, private readonly string $mark, private readonly ?Route $followed, private readonly ArrayObject $exposed)
                        {
                            parent::__construct();
                        }

                        public function load(mixed $class, ?string $type = null): RouteCollection
                        {
                            $routes = $this->inner->load($class, $type);
                            $load = count($this->loads);
                            // Because a loader may copy the routes of a collection into another one under other names, which leaves the aliases behind while the collection itself still ends in the final one with its aliases, each route is swapped for an exact copy that records every clone made of it, so a load whose routes were copied is known even when config displaced the copy.
                            foreach (null === $this->followed ? [] : $routes->all() as $name => $route) {
                                $copy = new ReflectionClass($this->followed)->newInstanceWithoutConstructor();
                                $copy->__unserialize($route->__serialize());
                                $copy->followAs($load, $this->exposed);
                                $routes->add((string) $name, $copy, $routes->getPriority((string) $name) ?? 0);
                            }
                            $this->loads[] = ['routes' => $routes->all(), 'resources' => $routes->getResources(), 'class' => new ReflectionClass($class)->getName()];
                            // Because an import prefixes the names of every route and alias its collection holds when it applies a name prefix, also after config displaced a route of it, an alias per route that points at no route travels with the collection and ends under the name the route's place has in the final collection; a route's own name and defaults would not, since a displaced route leaves the collection and config may set any default.
                            // Because config may tell a collection that holds dangling aliases from one that holds none, only the following load adds them; the plain one keeps the check by recorded name alone, and the gate refuses routes that differ between the two.
                            foreach (null === $this->followed ? [] : array_keys($routes->all()) as $position => $name) {
                                $routes->addAlias($this->mark.$load.'.'.$position, $this->mark);
                            }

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
            $isPair = static fn (mixed $controller): bool => is_array($controller) && 2 === count($controller) && is_string($controller[0] ?? null) && is_string($controller[1] ?? null);
            // Because config may tell the following load's routes from plain ones, the gate compares what each load registered, with priorities and aliases, and refuses routes that differ.
            // Because config may change any value of a route, such as its methods, schemes, condition or a default, or point an alias elsewhere, every value of each route and the target of each alias count, and serialize() keeps every scalar exactly, also a string JSON cannot hold.
            // Because running an object's code would let it answer anything, an object counts by its class and its properties as PHP stores them, read without calling a method of it, each value tagged by its type so no array reads like an object; the hook's own Route subclass counts as Route without its two properties. An object of an internal class or a subclass of one, other than an enum case or a stdClass, keeps state no property shows, so it gets a value drawn for this load and the gate fails closed. The controller counts as the listing shows it, since the unnamed list judges every other one. Because serialize() writes a resource as the number zero, a resource gets a value drawn for this load too, and because it rounds a float to serialize_precision, which config may lower, a float counts by its eight bytes. Because an array may hold itself by reference, a reference counts by the order it was first met in, which both loads share, at its first occurrence too, so every value is read once and in full.
            $followedClass = isset($followed) ? $followed::class : null;
            $valueOf = static function (mixed $value, SplObjectStorage $seen, ArrayObject $references) use (&$valueOf, $followedClass): array {
                if (is_array($value)) {
                    $items = [];
                    foreach (array_keys($value) as $key) {
                        $reference = ReflectionReference::fromArrayElement($value, $key)?->getId();
                        if (null !== $reference && isset($references[$reference])) {
                            $items[$key] = ['reference', $references[$reference]];
                            continue;
                        }
                        if (null !== $reference) {
                            $references[$reference] = count($references);
                            $items[$key] = ['referenced', $references[$reference], $valueOf($value[$key], $seen, $references)];
                            continue;
                        }
                        $items[$key] = $valueOf($value[$key], $seen, $references);
                    }

                    return ['array', $items];
                }
                if (is_float($value)) {
                    return ['float', bin2hex(pack('e', $value))];
                }
                if (str_starts_with(get_debug_type($value), 'resource')) {
                    return ['unread', bin2hex(random_bytes(16))];
                }
                if (!is_object($value)) {
                    return [get_debug_type($value), $value];
                }
                if ($seen->offsetExists($value)) {
                    return ['seen', $seen[$value]];
                }
                $seen[$value] = count($seen);
                for ($class = new ReflectionClass($value); false !== $class; $class = $class->getParentClass()) {
                    if ($class->isInternal() && !$value instanceof UnitEnum && $value::class !== stdClass::class) {
                        return ['unread', bin2hex(random_bytes(16))];
                    }
                }
                $own = null === $followedClass ? null : "\0".$followedClass."\0";
                $properties = array_filter(get_mangled_object_vars($value), static fn (int|string $key): bool => null === $own || !str_starts_with((string) $key, $own), ARRAY_FILTER_USE_KEY);

                return ['object', $value::class === $followedClass ? Route::class : $value::class, array_map(static fn (mixed $item): array => $valueOf($item, $seen, $references), $properties)];
            };
            // Because the gate judges the collection the boot loaded by what the reload recorded, the two must hold the same routes: each name in both, with the same path, defaults, requirements, options, host, schemes, methods and condition; the values are read as Route stores them, since a getter of a route subclass may change what main's listing compiles, and the controller counts as the listing shows it; a route that differs fails the gate closed.
            $comparable = static function (Route $route) use ($isPair, $valueOf): array {
                $stored = array_map(static fn (string $property): mixed => new ReflectionProperty(Route::class, $property)->getValue($route), ['path' => 'path', 'host' => 'host', 'schemes' => 'schemes', 'methods' => 'methods', 'defaults' => 'defaults', 'requirements' => 'requirements', 'options' => 'options', 'condition' => 'condition']);
                // Because the copied defaults keep any PHP reference among them, the controller is taken out before its listed form goes in, so the write lands in a slot of this copy and never in the value the route and its other defaults share.
                if (array_key_exists('_controller', $stored['defaults'])) {
                    $controller = $stored['defaults']['_controller'];
                    unset($stored['defaults']['_controller']);
                    $stored['defaults']['_controller'] = is_string($controller) || $isPair($controller) ? $controller : null;
                }
                ksort($stored['defaults']);
                ksort($stored['requirements']);
                ksort($stored['options']);

                return $valueOf($stored, new SplObjectStorage(), new ArrayObject());
            };
            // Because a loader may return a route object or a collection the boot's load already returned, and change it on the reload, the boot's values are read before the reload, so a change the reload makes to a shared object still differs from them.
            $bootValues = null === $booted ? null : array_map($comparable, $booted->all());
            $routes = $router->getRouteCollection();
            // Because the boot's collection may change a route the reload shares with it on any call, the reload's routes and values are read before the next call on the boot's collection; this is the first call on the reload either way, so main's order of calls on it is kept.
            $reloaded = null === $booted ? null : $routes->all();
            $reloadValues = null === $bootValues ? [] : array_map($comparable, $reloaded ?? []);
            $exposed = null === $exposed ? [] : $exposed->getArrayCopy();
            $classOf = static fn (array $resources): array => array_values(array_unique(array_map(static fn (ResourceInterface $resource): string => substr((string) $resource, strlen('reflection.')), array_values(array_filter($resources, static fn (ResourceInterface $resource): bool => $resource instanceof ReflectionClassResource)))));
            // Because the router serves the collection the kernel's boot loaded, its class resources are the final ones, so a class only that first load imported reached no wrapped loader and is answered as unobserved.
            $final = $classOf(($booted ?? $routes)->getResources());
            // Because an import that reaches no wrapped loader leaves its routes and its class unrecorded, they count as configured, and because a loader may drop a class resource main needs, only a class both a wrapped load and the final collection hold verifies routes; a router that is no routing component's keeps the collection's own resources and answers no replacement.
            $classes = null === $loads ? $final : array_values(array_intersect($final, $classOf(array_merge([], ...array_column($loads->getArrayCopy(), 'resources')))));
            // Because a config route may replace a route an attribute load past the wrapped loaders produced, under a name no wrapped load recorded, such a load is answered so the gate fails closed.
            $unobserved = null === $loads ? [] : array_values(array_diff($final, $classes));
            // Because the recorded route objects are held until the end, no discarded route's ID is reused, so a final route that is none of them is configured.
            $recorded = new SplObjectStorage();
            $loadedNames = [];
            $recordedAt = [];
            // Because another class may declare a route under the same name, a recorded route counts by its name and the class whose load recorded it.
            foreach (null === $loads ? [] : $loads->getArrayCopy() as $load => ['routes' => $loadedRoutes, 'class' => $declaring]) {
                foreach (array_keys($loadedRoutes) as $position => $name) {
                    $loadedNames[$load.'.'.$position] = (string) $name;
                    $recorded[$loadedRoutes[$name]] = [(string) $name, $declaring];
                    $recordedAt[$load.'.'.$position] = $loadedRoutes[$name];
                }
            }
            // Because collection code may change routes whenever the collection is called, phase 1 is main's check by recorded name, in main's order of calls on the collection, holding the same values main holds until its listing: the same calls on the collection in the same order, before any other call, priorities read only under a recorded name; only each name's verdict is kept, and phase 2 below, the check by final name, only adds to it.
            $recordedNames = array_fill_keys(array_unique($loadedNames), true);
            $valuesOf = static function (Route $route, ?int $priority): array {
                [$defaults, $requirements, $options] = [$route->getDefaults(), $route->getRequirements(), $route->getOptions()];
                ksort($defaults);
                ksort($requirements);
                ksort($options);

                return [$route->getPath(), $route->getHost(), $defaults, $requirements, $options, $route->getSchemes(), $route->getMethods(), $route->getCondition(), $priority ?? 0];
            };
            // Because the rule reads no default but the controller, and the unnamed list already judges a controller that is neither a string nor a pair of strings, only the controller is listed, as null when it is neither, so no other default (an object that would run the change's code, an array that holds itself) is serialized; a route without a controller lists none, so it stays apart from one whose controller is null.
            $controllerOf = static function (Route $route) use ($isPair): array {
                if (!$route->hasDefault('_controller')) {
                    return [];
                }
                $controller = $route->getDefault('_controller');

                return ['_controller' => is_string($controller) || $isPair($controller) ? $controller : null];
            };
            $reloaded ??= $routes->all();
            $replaced = array_filter($reloaded, static fn (Route $route, int|string $name): bool => isset($recordedNames[(string) $name]) && !$recorded->offsetExists($route), ARRAY_FILTER_USE_BOTH);
            $bootedRoutes = null === $booted ? [] : $booted->all();
            $changed = [];
            foreach (null === $bootValues ? [] : array_unique(array_map(strval(...), [...array_keys($bootValues), ...array_keys($reloadValues)])) as $name) {
                if (!isset($bootValues[$name], $reloadValues[$name]) || $bootValues[$name] !== $reloadValues[$name]) {
                    $changed[] = $name;
                }
            }
            foreach ($bootedRoutes as $name => $route) {
                $attribute = $routes->get((string) $name);
                if (isset($recordedNames[(string) $name]) && (null === $attribute || !$recorded->offsetExists($attribute) || $valuesOf($route, $booted->getPriority((string) $name)) !== $valuesOf($attribute, $routes->getPriority((string) $name)))) {
                    $replaced[$name] = $route;
                }
            }
            $set = array_filter(array_map(static fn (Route $route): array => $route->getDefaults(), ($booted ?? $routes)->all()), static fn (array $defaults): bool => array_key_exists('_controller', $defaults));
            $unnamed = array_filter($set, static fn (array $defaults): bool => !is_string($defaults['_controller']) && !$isPair($defaults['_controller']));
            // Because this run already holds the collection the router serves, it lists that collection the way debug:router does, compiling each route, so no other console boots only to list the routes; the listing is a JSON text of its own, so its objects decode as the listing of debug:router does.
            // Because compiling a route may write its locale into its path, also into another name's route config added from that route, each listing compiles its routes one after the other, as debug:router does, reading each route's path just before compiling it; the served listing comes first, since a collection the boot loaded may share its route objects with the reload.
            $listed = static fn (array $collection): array => array_map(static fn (Route $route): array => ['path' => $route->getPath(), 'host' => '' === $route->getHost() ? 'ANY' : $route->getHost(), 'defaults' => $controllerOf($route), 'pathRegex' => $route->compile()->getRegex()], $collection);
            // Because a later call on the collection may remove or change a route, also through a PHP reference the listing would hold, the served listing is taken and encoded here, where main takes it, so nothing the final-name checks call can drop or change a finding main reports.
            $bootListing = json_encode($listed(($booted ?? $routes)->all()), JSON_THROW_ON_ERROR);
            // Because a route keeps its place's alias wherever its collection goes, the name before the mark, the prefixes every import applied, joined to the loaded name tells the final name of that place; a place may end under several names when its collection was added more than once, and the aliases are dropped so nothing else reads them.
            $places = [];
            foreach (array_keys($routes->getAliases()) as $alias) {
                $at = null === $mark ? false : strpos((string) $alias, $mark);
                if (false !== $at) {
                    $routes->remove((string) $alias);
                    $key = substr((string) $alias, $at + strlen($mark));
                    if (isset($loadedNames[$key])) {
                        $places[$key][] = substr((string) $alias, 0, $at).$loadedNames[$key];
                    }
                }
            }
            $served = $routes->all();
            // Because a localized prefix renames each route of its collection to the route's name, a dot and the locale, while the aliases, which point at no route, keep their names, a place also ends under every served name that adds a dot and more to one of its names.
            foreach ($places as $key => $names) {
                foreach (array_map(strval(...), array_keys($served)) as $name) {
                    if (array_any($names, static fn (string $placeName): bool => str_starts_with($name, $placeName.'.'))) {
                        $places[$key][] = $name;
                    }
                }
            }
            $firstLoad = null === $booted ? [] : $booted->all();
            // Because Symfony refuses an alias that resolves in a circle, and a collection may answer a lookup with another route than its listing holds, every name the boot's first load held is looked up in the reload, as the check by recorded name does, and the route the lookup returns is judged as well, so config whose aliases cannot resolve fails the gate closed; because collection code a later lookup or priority read runs may change a route an earlier lookup returned, also through a PHP reference among its values, each name is decided right after its own lookup, in the order the check by recorded name reads it, and only whether it equals is kept; a name whose lookup returns no recorded route is decided before any other call.
            $equalAt = [];
            foreach (array_map(strval(...), array_keys($firstLoad)) as $name) {
                $looked = $routes->get($name);
                if (null === $looked || !$recorded->offsetExists($looked) || !isset($served[$name])) {
                    $equalAt[$name] = false;
                    continue;
                }
                $values = $valuesOf($firstLoad[$name], $booted?->getPriority($name));
                $priority = $routes->getPriority($name);
                $equalAt[$name] = $values === $valuesOf($looked, $priority) && $values === $valuesOf($served[$name], $priority);
            }
            // Because a route that names no controller still takes the attribute route's path away, a configured route is told by its identity alone, whatever its defaults hold; because the boot's first load went past every wrapped loader, a route it held is configured unless both the route the reload lists and the one its lookup returns under that name are recorded and equal it in every value, its priority among them, since an exact repeat only that load registered serves what the attribute route serves.
            $configuredAt = static function (string $name) use ($served, $equalAt, $recorded): bool {
                $attribute = $served[$name] ?? null;
                if (null !== $attribute && !$recorded->offsetExists($attribute)) {
                    return true;
                }

                return isset($equalAt[$name]) && !$equalAt[$name];
            };
            // Because config can read and rename the aliases, a configured route under a name a wrapped load recorded is a replacement whatever the aliases tell, as on the gate before final names; the final-name check only adds to it.
            foreach (array_unique($loadedNames) as $name) {
                if ($configuredAt($name)) {
                    $replaced[$name] = true;
                }
            }
            foreach ($places as $names) {
                foreach (array_filter($names, $configuredAt) as $name) {
                    $replaced[$name] = true;
                }
            }
            // Because a loader that copies the routes of a collection into another one leaves the aliases behind, a recorded route without a place, or one of a load a route of which was cloned, could end under any prefix of its loaded name besides its places, so a configured route whose name ends with that name is lost and the gate fails closed.
            $candidates = array_map(strval(...), array_keys($served + $firstLoad));
            $lost = [];
            // Because a loader may move a route away from the name its place ends under, rename the place's alias, also onto a name a second import of the same class serves, or put another route at it, a place counts as tracked only where one of its names serves the very route object it recorded, or a replacement the gate already names.
            $untracked = !$follow ? [] : array_filter($loadedNames, static fn (string $key): bool => !array_any($places[$key] ?? [], static fn (string $name): bool => isset($replaced[$name]) || (isset($served[$name]) && $served[$name] === $recordedAt[$key])) || isset($exposed[(int) strtok($key, '.')]), ARRAY_FILTER_USE_KEY);
            // Because a loader may also move a route to a name that keeps nothing of its loaded name before config displaces it there, or copy it to such a name and keep the original, an untracked place whose route the collection serves under no name, or one of a load a route of which was cloned, leaves every configured route lost anywhere.
            $servedRoutes = new SplObjectStorage();
            foreach ($served as $route) {
                $servedRoutes->offsetSet($route);
            }
            foreach ($untracked as $key => $loadedName) {
                $anywhere = isset($exposed[(int) strtok($key, '.')]) || !$servedRoutes->offsetExists($recordedAt[$key]);
                foreach (array_filter($candidates, static fn (string $name): bool => ($anywhere || str_ends_with($name, $loadedName)) && !isset($replaced[$name]) && $configuredAt($name)) as $name) {
                    $lost[$name] = $anywhere || ($lost[$name] ?? false);
                }
            }
            // Because a name prefix or import only the boot's first load applies reaches no wrapped loader, so no reload records the final name it gives a place, a configured route that load serves under a name that ends with a recorded route's name is lost too, also when the reload serves an equal configured route under that name, since only a recorded route there tells the boot served no replacement.
            foreach (array_map(strval(...), array_keys($firstLoad)) as $name) {
                if (!isset($replaced[$name]) && array_any(array_unique($loadedNames), static fn (string $loadedName): bool => str_ends_with($name, $loadedName)) && $configuredAt($name)) {
                    $lost[$name] ??= false;
                }
            }
            // Because compiling a route compiles its host with requirements it may then remove, and may write its locale into its path, each route's values are read before the reload's own listing compiles it, and the listing is the answer's own unless the boot loaded a collection of its own; because a loader may have compiled a route already, whose cached host pattern then outlives the requirements it came from, the compiled host pattern of each route counts too.
            $values = [];
            foreach ($routes->all() as $name => $route) {
                $own = $valuesOf($route, $routes->getPriority((string) $name));
                $own[2] = array_replace($own[2], $controllerOf($route));
                $values[(string) $name] = $valueOf($own, new SplObjectStorage(), new ArrayObject());
            }
            $listing = null === $booted ? $bootListing : json_encode($listed($routes->all()), JSON_THROW_ON_ERROR);
            $hostPatterns = array_map(static fn (Route $route): ?string => $route->compile()->getHostRegex(), $routes->all());
            $digest = hash('sha256', serialize([$listing, $hostPatterns, $values, array_map(static fn (Alias $alias): string => $alias->getId(), $routes->getAliases())]));
            file_put_contents(%2$s, json_encode(['loaded' => [$digest], 'routes' => $bootListing, 'classes' => $classes, 'unnamed' => array_map(strval(...), array_keys($unnamed)), 'replaced' => array_map(strval(...), array_keys($replaced)), 'lost' => array_map(strval(...), array_keys(array_filter($lost, static fn (bool $anywhere): bool => !$anywhere))), 'lostAnywhere' => array_map(strval(...), array_keys(array_filter($lost))), 'unobserved' => $unobserved, 'changed' => $changed], JSON_THROW_ON_ERROR));
        });

        PHP;

    // Because only the booted console resolves every import, environment and closure of the config, the attributes are read there with Symfony's own loader, for the environment the routes were listed in; Symfony calls a controller name that is a function before it looks up a service of that ID, so functions are read first, before loading a class may declare one; a class alias may name an application class under any namespace, so each name is answered with the class it reflects to; a subclass outside the namespace serves the methods of its application parents, so a class counts as an application class when it or a parent at any depth is in the Intakt\ namespace (decision of issue #4366), and that is answered too; only application classes have their attributes read, and of them only those an attribute import loaded, which Symfony's AttributeClassLoader records as a resource of the route collection, so a config route that copies an attribute nobody imports is told from it, and an abstract class, which no import loads, is answered with no routes; the kernel class comes first in the list, then the classes imports loaded, an empty name and the names to read; every name is autoloaded before one is read, since loading a later class may declare an earlier name's alias; a numeric route name reaches the loop as an integer key, so it is cast back to the string it is; the router lists each path with its container parameters resolved, so Symfony's own router resolves a path that holds a percent sign, with the parameters of a kernel booted for it, and one it cannot resolve is answered with no path.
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
                $own = array_any([$class, ...class_parents($class)], static fn (string $name): bool => 0 === strncasecmp($name, 'Intakt\\', 7));
                if ($own && in_array($class, $imported, true)) {
                    foreach ($loader->load($class)->all() as $name => $route) {
                        $routes[] = ['name' => (string) $name, 'path' => $listedPath($route->getPath()), 'controller' => $route->getDefault('_controller')];
                    }
                }
                $read['routes'][$spelled] = ['class' => $class, 'own' => $own, 'routes' => $routes];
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

    private const string NO_SERVICE_LIST = 'debug:container printed no service list in JSON, so controllers named by service ID cannot be read';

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

        $listed = $this->listedClassesIn($listings);

        if (null === $listed) {
            return self::NO_SERVICE_LIST;
        }

        // Because a config route that names no controller may replace an attribute route as well, the routes are always read in the run that answers replacements, which lists them too.
        $loaded = $this->loadedRoutes($listed['kernel'] ?? null, $console);

        return is_string($loaded) ? self::UNREADABLE.$loaded : $this->judged($loaded, $listings, $console);
    }

    /**
     * @param list<array<mixed>> $listings
     *
     * @return array<int|string, string>|null
     */
    private function listedClassesIn(array $listings): ?array
    {
        $listed = RouteNamesFollowUseCases::classOfServiceFrom(...$listings);

        // Because a synthetic service is whatever object is set at run time, its declared class says nothing and it stands for no name; only the kernel is known to be the class listed.
        return null === $listed ? null : array_diff_key(array_fill_keys($this->servicesIn($listings, 'synthetic'), ''), ['kernel' => '']) + $listed;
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
     * @return array{routes: RouteCollection, classes: list<string>, unnamed: list<string>, replaced: list<string>, lost: list<string>, lostAnywhere: list<string>, unobserved: list<string>, changed: list<string>, differs: list<string>}|string
     */
    private function loadedRoutes(?string $kernel, BootedConsole $console): array|string
    {
        if (null === $kernel) {
            return 'the service list names no kernel class';
        }

        $plain = $this->importsReadIn($console, $kernel, 'plain');

        if (is_string($plain)) {
            return $plain;
        }

        $followed = $this->importsReadIn($console, $kernel, 'follow');

        return is_string($followed) ? $followed : new RouteLoads()->merged($plain, $followed);
    }

    /**
     * @return array{loaded: list<string>, routes: RouteCollection, classes: list<string>, unnamed: list<string>, replaced: list<string>, lost: list<string>, lostAnywhere: list<string>, unobserved: list<string>, changed: list<string>}|string
     */
    private function importsReadIn(BootedConsole $console, string $kernel, string $mode): array|string
    {
        // Because --help describes the command instead of running it, the console loads no routes before the hook does.
        $answer = $console->answerAtShutdown(self::READ_IMPORTS, [$kernel, $mode], ['--help']);

        if (is_string($answer)) {
            return $answer;
        }

        $routes = is_string($answer->routes ?? null) ? $console->listedRoutesIn($answer->routes) : 'the answer holds no route list';

        if (is_string($routes)) {
            return $routes;
        }

        $classes = $this->stringsIn($answer->classes ?? null);
        $unnamed = $this->stringsIn($answer->unnamed ?? null);
        $replaced = $this->stringsIn($answer->replaced ?? null);
        $lost = $this->stringsIn($answer->lost ?? null);
        $lostAnywhere = $this->stringsIn($answer->lostAnywhere ?? null);
        $unobserved = $this->stringsIn($answer->unobserved ?? null);
        $changed = $this->stringsIn($answer->changed ?? null);
        $loaded = new RouteLoads()->digestIn($answer->loaded ?? null);

        return in_array(null, [$classes, $unnamed, $replaced, $lost, $lostAnywhere, $unobserved, $changed, $loaded], true) ? 'the answer holds no list of imported classes, of routes that name no controller, of config routes that replace or may replace an attribute route, of attribute loads the gate did not watch, of routes that changed between loads or of exactly one digest of the loaded routes' : ['loaded' => $loaded, 'routes' => $routes, 'classes' => [$kernel, ...$classes], 'unnamed' => $unnamed, 'replaced' => $replaced, 'lost' => $lost, 'lostAnywhere' => $lostAnywhere, 'unobserved' => $unobserved, 'changed' => $changed];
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
     * @param array{routes: RouteCollection, classes: list<string>, unnamed: list<string>, replaced: list<string>, lost: list<string>, lostAnywhere: list<string>, unobserved: list<string>, changed: list<string>, differs: list<string>} $loaded
     * @param list<array<mixed>>                                                                                                                                                                                                           $listings
     *
     * @return list<string>|string
     */
    private function judged(array $loaded, array $listings, BootedConsole $console): array|string
    {
        $listed = $this->listedClassesIn($listings) ?? [];
        $routes = $loaded['routes'];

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

        $unobserved = array_map(static fn (string $class): string => sprintf('Routes of %s were loaded past the attribute loaders the gate watches, so a config route that replaces one of them cannot be told apart: import the class with the "attribute" type.', $class), $loaded['unobserved']);

        // Because a lost route may stand where the served collection holds no route, its finding does not wait for the listing.
        $lost = array_map(static fn (string $name): string => sprintf('Route "%s" may replace an attribute route whose final name the gate cannot tell, because a loader kept the route but dropped what the gate follows it by, and its name ends with that route\'s name. Remove the route from config or give it a name that does not end with an attribute route\'s name, and import the class with the "attribute" type.', $name), $loaded['lost']);

        // Because a loader that moved or copied the route out of its place may have put it under any name, such a finding names no rename that would clear it.
        $lostAnywhere = array_map(static fn (string $name): string => sprintf('Route "%s" may replace an attribute route whose final name the gate cannot tell, because a loader moved or copied that route out of the place the gate follows it by, so a config route under any name may stand in for it. Import the class with the "attribute" type and keep its routes where the import puts them, or remove the route from config.', $name), $loaded['lostAnywhere']);

        return [...new RoutesUseTheirAttributes($classOfService, $read['routes'], $read['functions'], $loaded['replaced'])->findingsIn($routes), ...$lost, ...$lostAnywhere, ...$unobserved, ...$loaded['differs'], ...$loaded['changed']];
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
