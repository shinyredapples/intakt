<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Infrastructure;

use Intakt\Core\Dashboard\Contract\DashboardRoutes;
use Symfony\Component\Routing\Exception\ExceptionInterface;
use Symfony\Component\Routing\RouterInterface;
use Twig\Attribute\AsTwigFunction;
use Uri\WhatWg\Url;

// A project's name is free text, so /projects/<name> can be the address of a fixed page (new) or of another project's overview (a name ending in /overview). The router itself says whether the plain address leads back to this project, so no list of reserved names is kept beside the routes.
final readonly class ProjectPaths
{
    // Stands where the name goes in a generated address: the overview route has text after it, so the name's place is found, not assumed to be the end.
    private const string NAME_PLACE = 'name-of-the-project';

    public function __construct(
        private RouterInterface $router,
    ) {
    }

    #[AsTwigFunction('project_path')]
    public function of(string $name): string
    {
        foreach ([DashboardRoutes::SHOW_PROJECT, DashboardRoutes::SHOW_PROJECT_OVERVIEW] as $route) {
            foreach ([$this->router->generate($route, ['name' => $name]), $this->withSlashesEscaped($route, $name)] as $path) {
                if ($this->reachesWhenSent($path, $route, $name)) {
                    return $path;
                }
            }
        }

        // Unchecked, and known not to open the project: a name that is a dot segment by itself (. or ..) gets here. A browser removes it in every path form, escaped or not, so no address of these routes reaches such a project.
        return $this->router->generate(DashboardRoutes::SHOW_PROJECT_OVERVIEW, ['name' => $name]);
    }

    // A browser removes dot segments (also as %2E) before it sends the request, so a name like team/../alpha needs its slashes escaped to stay one segment.
    private function withSlashesEscaped(string $route, string $name): string
    {
        $around = $this->router->generate($route, ['name' => self::NAME_PLACE]);
        $place = (int) strrpos($around, self::NAME_PLACE);

        return substr_replace($around, rawurlencode($name), $place, strlen(self::NAME_PLACE));
    }

    private function reachesWhenSent(string $path, string $route, string $name): bool
    {
        $sent = new Url('http://localhost'.$path)->getPath();

        return $sent === $path && $this->leadsTo($path, $route, $name);
    }

    private function leadsTo(string $path, string $expectedRoute, string $name): bool
    {
        try {
            $route = $this->router->match(rawurldecode(substr($path, strlen($this->router->getContext()->getBaseUrl()))));
        } catch (ExceptionInterface) {
            return false;
        }

        return $expectedRoute === ($route['_route'] ?? null) && $name === ($route['name'] ?? null);
    }
}
