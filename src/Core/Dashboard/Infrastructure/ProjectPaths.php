<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Infrastructure;

use Intakt\Core\Dashboard\Contract\DashboardRoutes;
use Symfony\Component\Routing\Exception\ExceptionInterface;
use Symfony\Component\Routing\RouterInterface;
use Twig\Attribute\AsTwigFunction;
use Uri\WhatWg\Url;

// A project's name is free text, so /projects/<name> can be the address of a fixed page (new) or of another project's overview (a name ending in /overview). The router itself says whether the plain address leads back to this project, so no list of reserved names is kept beside the routes. A name no address reaches gets null, because a link to another project is worse than none: Symfony's matcher refuses every path whose decoded form holds a dot segment (. or ..), so a name with one has no address.
final readonly class ProjectPaths
{
    // Stands where the name goes in a generated address: the overview route has text after it, so the name's place is found, not assumed to be the end.
    private const string NAME_PLACE = 'name-of-the-project';

    private const string DOT_SEGMENT = '~(?:^|/)\.\.?(?:/|$)~D';

    public function __construct(
        private RouterInterface $router,
    ) {
    }

    #[AsTwigFunction('project_path')]
    public function of(string $name): ?string
    {
        foreach ([DashboardRoutes::SHOW_PROJECT, DashboardRoutes::SHOW_PROJECT_OVERVIEW] as $route) {
            foreach ($this->candidatesOf($route, $name) as $path) {
                if ($this->reachesWhenSent($path, $route, $name)) {
                    return $path;
                }
            }
        }

        return null;
    }

    // None for a name with a dot segment, because the generator refuses it and logs an error, and the matcher refuses its escaped form too.
    /**
     * @return list<string>
     */
    private function candidatesOf(string $route, string $name): array
    {
        return 1 === preg_match(self::DOT_SEGMENT, $name) ? [] : [$this->router->generate($route, ['name' => $name]), $this->withSlashesEscaped($route, $name)];
    }

    // Tried after the generated address, with the whole name percent-encoded in its place, because the router alone says which of the two leads back to the project.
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
        // Still escaped, as a request delivers it, because the matcher decodes the path once itself: decoding it here too would read alpha%2Fbeta as alpha/beta.
        try {
            $route = $this->router->match(substr($path, strlen($this->router->getContext()->getBaseUrl())));
        } catch (ExceptionInterface) {
            return false;
        }

        return $expectedRoute === ($route['_route'] ?? null) && $name === ($route['name'] ?? null);
    }
}
