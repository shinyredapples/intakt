<?php

declare(strict_types=1);

namespace Intakt\Gates\Routing;

use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

final readonly class RoutesUseTheirAttributes
{
    private const string OWN_NAMESPACE = 'intakt\\';

    /**
     * @param array<int|string, string> $classOfService
     * @param array<mixed>              $attributeRoutes
     * @param list<string>              $functions
     * @param list<string>              $replacing
     */
    public function __construct(private array $classOfService, private array $attributeRoutes, private array $functions, private array $replacing = [])
    {
    }

    /**
     * @return list<string>
     */
    public function namesToReadIn(RouteCollection $routes): array
    {
        $names = [];

        // Because a class alias outside the Intakt\ namespace may name an application class, every controller goes to the booted console, which answers with the class each name reflects to; a name without a method goes there as spelled too, since it may name a function.
        foreach ($routes as $route) {
            $spelled = $this->servedDefaultOf($route);
            $controller = $this->controllerIn($spelled);

            if (null !== $controller) {
                $names[] = $controller[0];
            }

            if (is_string($spelled) && !str_contains($spelled, '::')) {
                $names[] = $spelled;
            }
        }

        return array_values(array_unique(array_filter($names, static fn (string $name): bool => '' !== $name)));
    }

    /**
     * @return list<string>
     */
    public function targetsIn(RouteCollection $routes): array
    {
        $targets = array_map(fn (Route $route): ?string => $this->targetIn($this->servedDefaultOf($route))[0] ?? null, array_values($routes->all()));

        // Because a service listed without a name is refused whatever it is, it is not looked up.
        return array_values(array_unique(array_filter($targets, fn (?string $target): bool => null !== $target && '' !== ($this->classOfService[$target] ?? $target))));
    }

    /**
     * @param list<string> $factoryServices
     *
     * @return list<string>
     */
    public function servicesToBuildIn(RouteCollection $routes, array $factoryServices): array
    {
        return array_values(array_filter($this->targetsIn($routes), fn (string $id): bool => isset($this->classOfService[$id]) && $this->isBuiltToBeJudged($id, $factoryServices)));
    }

    /**
     * @return list<string>
     */
    public function findingsIn(RouteCollection $routes): array
    {
        // Because the collection keeps its routes in a PHP array, which turns a route name such as "123" into an integer key, whatever its docblock says.
        /** @var array<int|string, Route> $all */
        $all = $routes->all();
        // Because a rule that already refuses a route says best what to do about it, a replacement is named only for a route no rule refused.
        $findings = array_map(fn (int|string $name): ?string => $this->findingFor((string) $name, $all[$name]) ?? $this->replacement((string) $name), array_keys($all));

        return array_values(array_filter($findings, is_string(...)));
    }

    // Because a route whose path or host holds _controller is refused whatever its default, that default is neither looked up nor built.
    private function servedDefaultOf(Route $route): mixed
    {
        return $this->takesTheControllerFromTheRequest($route) ? null : $route->getDefault('_controller');
    }

    /**
     * @return array{string, string}|null
     */
    private function controllerIn(mixed $controller): ?array
    {
        $target = $this->targetIn($controller);

        return null === $target ? null : [ltrim($this->classOfService[$target[0]] ?? $target[0], '\\'), $target[1]];
    }

    /**
     * @return array{string, string}|null
     */
    private function targetIn(mixed $controller): ?array
    {
        // Because a spelling serves whatever Symfony resolves it to, this follows ControllerResolver::getController() and createController() and then ContainerControllerResolver::instantiateController() of the locked version, which takes the two parts of an array as they are, in any order of its keys, since a service ID may hold :: itself.
        if (is_array($controller)) {
            return 2 === count($controller) && is_string($controller[0] ?? null) && is_string($controller[1] ?? null) ? [ltrim($controller[0], '\\'), $controller[1]] : null;
        }

        // Because Symfony calls a name that is a function before it looks up a service of that ID, such a route serves no class.
        if (!is_string($controller) || in_array($controller, $this->functions, true)) {
            return null;
        }

        // Because Symfony calls a class or service named without a method as an invokable controller.
        [$target, $method] = [...explode('::', $controller, 2), '__invoke'];

        // Because ContainerControllerResolver strips every leading backslash before it looks up the service ID, \probe.show names the service probe.show.
        return [ltrim($target, '\\'), $method];
    }

    /**
     * @param list<string> $factoryServices
     */
    private function isBuiltToBeJudged(string $target, array $factoryServices): bool
    {
        // Because a service built by a factory serves whatever the factory returns, its declared class says nothing, and a service declared with a class outside the Intakt\ namespace may still serve an application class, so the booted console builds it and answers with the class it is.
        return !$this->isOwn($this->classOfService[$target]) || in_array($target, $factoryServices, true);
    }

    private function findingFor(string $name, Route $route): ?string
    {
        $spelled = $route->getDefault('_controller');
        $controller = $this->controllerIn($spelled);

        // Because a closure, an anonymous class or an object set at run time tells no class and method to read attributes of, such a route is refused instead of resolved; the console lists a closure or another object as an array, so whatever is set and is neither a string nor a list of two strings is refused too.
        return match (true) {
            $this->takesTheControllerFromTheRequest($route) => $this->fromTheRequest($name),
            null === $controller && $route->hasDefault('_controller') && !is_string($spelled) => $this->unnamed($name),
            null === $controller => $this->ambiguous($name, $route),
            '' === $controller[0] => $this->unnamed($name),
            default => $this->findingOn($name, $route, $controller),
        };
    }

    // Because Symfony's Route keeps only {name} or {!name} of an inline requirement or default, and the matcher merges the path's and the host's values over the defaults, a route whose path or host holds _controller serves whatever the request names.
    private function takesTheControllerFromTheRequest(Route $route): bool
    {
        return array_any([$route->getPath(), $route->getHost()], static fn (string $pattern): bool => 1 === preg_match('/\{!?_controller\}/', $pattern));
    }

    private function fromTheRequest(string $name): string
    {
        return sprintf('Route "%s" takes its controller from the path or host, so what serves it cannot be told: put #[Route] on a named controller class and remove the route from config.', $name);
    }

    private function unnamed(string $name): string
    {
        return sprintf('Route "%s" is served by a closure, an object of an anonymous class, one set at run time or a controller that names no class and method, so its #[Route] attributes cannot be read: put #[Route] on a named controller class and remove the route from config.', $name);
    }

    // Because a function may be declared where the console boots and not where the application serves requests, which then serves the service or class of that name, a name that is both a function and one of those is refused; the finding names only the route, since the console lists the controller with its container parameters resolved.
    private function ambiguous(string $name, Route $route): ?string
    {
        $function = $route->getDefault('_controller');

        if (!is_string($function) || (!isset($this->classOfService[ltrim($function, '\\')]) && !isset($this->attributeRoutes[$function]))) {
            return null;
        }

        return sprintf('Route "%s" names a controller that is both a function and a service or class, so what serves it cannot be told: rename one of them, or put #[Route] on the controller class and remove the route from config.', $name);
    }

    /**
     * @param array{string, string} $controller
     */
    private function findingOn(string $name, Route $route, array $controller): ?string
    {
        [$target] = $controller;
        $read = $this->attributeRoutes[$target] ?? null;
        $class = $this->classIn($read);

        // Because a name the console cannot load as a class is a vendor's function or service unless it is spelled in the Intakt\ namespace, only then does its route fail closed.
        if (null === $class) {
            return null === $read && !$this->isOwn($target) ? $this->vendorReplacement($name) : $this->unloadable($name);
        }

        // Because a class alias outside the Intakt\ namespace may stand for an application class, the class it reflects to decides.
        return match (true) {
            !$this->isOwn($class) => $this->vendorReplacement($name),
            !$this->isDeclaredIn($read, $name, $route) => $this->unverified($name, $class),
            default => null,
        };
    }

    private function classIn(mixed $read): ?string
    {
        return is_array($read) && is_string($read['class'] ?? null) && is_array($read['routes'] ?? null) ? $read['class'] : null;
    }

    // Because PHP class names ignore case, Symfony serves intakt\... just like Intakt\...
    private function isOwn(string $class): bool
    {
        return 0 === strncasecmp($class, self::OWN_NAMESPACE, strlen(self::OWN_NAMESPACE));
    }

    // Because a vendor controller is the vendor's to route, it passes, unless it takes the place of an attribute route, where moving it under a name of its own is the fix, not moving it into an attribute.
    private function vendorReplacement(string $name): ?string
    {
        return in_array($name, $this->replacing, true) ? sprintf('Route "%s" is served by a vendor controller in place of the route an attribute import loaded under that name: give the vendor route a name of its own.', $name) : null;
    }

    private function unloadable(string $name): string
    {
        return sprintf('Route "%s" is served by a controller class the booted console cannot load, so its #[Route] attributes cannot be read: name an existing controller class, and register the route with #[Route] on it instead of in config.', $name);
    }

    private function isDeclaredIn(mixed $read, string $name, Route $route): bool
    {
        $declared = is_array($read) && is_array($read['routes'] ?? null) ? $read['routes'] : [];
        $method = $this->controllerIn($route->getDefault('_controller'))[1] ?? null;

        return array_any($declared, fn ($attribute) => null !== $method && $this->declares($attribute, $name, $route->getPath()) && $this->sameMethod($attribute, $method));
    }

    // Because the console lists a path and a controller with their container parameters resolved, which may come from a secret, a finding names the route and its loaded class and repeats neither the path nor the method.
    private function unverified(string $name, string $class): string
    {
        return sprintf('Route "%s" of %s could not be verified as an attribute route: no #[Route] of a class an attribute import loaded declares its name, path and method. If config registers the route, remove it there and declare #[Route(name: %s)] on the controller method; if a factory returns this class, register the class itself as a controller with #[Route].', $name, $class, var_export($name, true));
    }

    private function declares(mixed $attribute, string $name, string $path): bool
    {
        return is_array($attribute) && $name === ($attribute['name'] ?? null) && $path === ($attribute['path'] ?? null);
    }

    // Because PHP method names ignore case, Symfony serves Class::Raw just like Class::raw.
    private function sameMethod(mixed $attribute, string $method): bool
    {
        $declared = is_array($attribute) ? $this->controllerIn($attribute['controller'] ?? null) : null;

        return null !== $declared && 0 === strcasecmp($declared[1], $method);
    }

    // Because a route config registers under an attribute route's name takes that route's place, whatever it repeats or changes, the finding names only the route, since the console lists its path and controller with their parameters resolved.
    private function replacement(string $name): ?string
    {
        return in_array($name, $this->replacing, true) ? sprintf('Route "%s" replaces a route an attribute import loaded under the same name, so it is registered in config whatever it repeats or changes: remove the route from config, or give it a name of its own.', $name) : null;
    }
}
