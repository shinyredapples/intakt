<?php

declare(strict_types=1);

namespace Intakt\Gates\Registration;

use Intakt\Gates\Routing\OwnControllers;
use Symfony\Component\DependencyInjection\Exception\ExceptionInterface;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

final readonly class RoutesDeclaredByAttributes
{
    private const string INVOKED = '__invoke';

    private ParameterBag $parameters;

    /**
     * @param array<string, list<array{string, string, string}>> $declared
     * @param array<string, mixed>                               $parameters
     */
    public function __construct(private OwnControllers $controllers, private array $declared, array $parameters)
    {
        $this->parameters = new ParameterBag($parameters);
    }

    /**
     * @return list<string>
     */
    public function findingsIn(RouteCollection $routes): array
    {
        $findings = [];

        // Because a route collection keeps its routes in a PHP array, a numeric name such as "123" comes back as an integer key.
        /** @var array<int|string, Route> $named */
        $named = $routes->all();

        foreach ($named as $key => $route) {
            $name = (string) $key;
            $controller = $this->controllers->classOf($route);

            if (null !== $controller && !$this->declares($controller, $name, $route)) {
                $action = self::INVOKED === $this->methodOf($route) ? $controller : $controller.'::'.$this->methodOf($route);
                $findings[] = sprintf("Route \"%s\" (%s) of %s is registered in config: routes of application classes use Symfony's attributes, so declare it with #[Route('%s', name: '%s')] on that controller class or method and remove it from the route config.", $name, $route->getPath(), $action, $route->getPath(), $name);
            }
        }

        return $findings;
    }

    // Because a config route may reuse an attribute route's name and path for another method of the same class, the method counts too.
    private function declares(string $controller, string $name, Route $route): bool
    {
        foreach ($this->declared[$controller] ?? [] as [$declaredName, $declaredPath, $declaredMethod]) {
            if ($declaredName === $name && $this->resolved($declaredPath) === $route->getPath() && 0 === strcasecmp($declaredMethod, $this->methodOf($route))) {
                return true;
            }
        }

        return false;
    }

    private function methodOf(Route $route): string
    {
        $controller = $route->getDefault('_controller');

        if (is_array($controller) && is_string($controller[1] ?? null)) {
            return $controller[1];
        }

        return is_string($controller) && str_contains($controller, '::') ? explode('::', $controller, 2)[1] : self::INVOKED;
    }

    // Because Symfony's router replaces %parameter% in a path with the container parameter and sets the result as the route's path again before it lists the route, the attribute's path is compared after the same two steps.
    private function resolved(string $path): string
    {
        try {
            $resolved = $this->parameters->unescapeValue($this->parameters->resolveValue($path));
        } catch (ExceptionInterface) {
            return $path;
        }

        return is_string($resolved) || is_int($resolved) || is_float($resolved) ? new Route((string) $resolved)->getPath() : $path;
    }
}
