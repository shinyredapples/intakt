<?php

declare(strict_types=1);

namespace Intakt\Gates\Registration;

use Intakt\Gates\Routing\OwnControllers;
use Symfony\Component\Routing\RouteCollection;

final readonly class RoutesDeclaredByAttributes
{
    /**
     * @param array<string, list<array{string, string}>> $declared the name and path of each route a controller class's #[Route] attributes declare, by class
     */
    public function __construct(private OwnControllers $controllers, private array $declared)
    {
    }

    /**
     * @return list<string>
     */
    public function findingsIn(RouteCollection $routes): array
    {
        $findings = [];

        foreach ($routes as $name => $route) {
            $controller = $this->controllers->classOf($route);

            if (null !== $controller && !in_array([$name, $route->getPath()], $this->declared[$controller] ?? [], true)) {
                $findings[] = sprintf("Route \"%s\" (%s) of %s is registered in config: routes of application classes use Symfony's attributes, so declare it with #[Route('%s', name: '%s')] on the controller class or method and remove it from the route config.", $name, $route->getPath(), $controller, $route->getPath(), $name);
            }
        }

        return $findings;
    }
}
