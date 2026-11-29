<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Infrastructure;

use Intakt\Core\Dashboard\Contract\DashboardRoutes;
use Symfony\Component\Routing\Exception\ExceptionInterface;
use Symfony\Component\Routing\RouterInterface;
use Twig\Attribute\AsTwigFunction;

// A project's name is free text, so /projects/<name> can be the address of a fixed page (new) or of another project's overview (a name ending in /overview). The router itself says whether the plain address leads back to this project, so no list of reserved names is kept beside the routes.
final readonly class ProjectPaths
{
    public function __construct(
        private RouterInterface $router,
    ) {
    }

    #[AsTwigFunction('project_path')]
    public function of(string $name): string
    {
        $plain = $this->router->generate(DashboardRoutes::SHOW_PROJECT, ['name' => $name]);

        return $this->leadsTo($plain, $name) ? $plain : $this->router->generate(DashboardRoutes::SHOW_PROJECT_OVERVIEW, ['name' => $name]);
    }

    private function leadsTo(string $path, string $name): bool
    {
        try {
            $route = $this->router->match(rawurldecode(substr($path, \strlen($this->router->getContext()->getBaseUrl()))));
        } catch (ExceptionInterface) {
            return false;
        }

        return DashboardRoutes::SHOW_PROJECT === ($route['_route'] ?? null) && $name === ($route['name'] ?? null);
    }
}
