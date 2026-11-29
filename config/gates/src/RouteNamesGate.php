<?php

declare(strict_types=1);

namespace Intakt\Gates;

use Intakt\Gates\Routing\RouteNamesFollowUseCases;

final class RouteNamesGate implements RunsTheChangesCode
{
    public function name(): string
    {
        return 'routes';
    }

    public function run(Workspace $workspace): GateResult
    {
        if (!is_file($workspace->root.'/bin/console')) {
            return GateResult::failedBecause($this->name(), 'bin/console not found, so the routes cannot be read');
        }

        $cache = ScratchDirectory::create('intakt-routes');

        if (!$cache instanceof ScratchDirectory) {
            return GateResult::failedBecause($this->name(), 'no temporary cache directory could be created, so the routes cannot be read');
        }

        try {
            $outcome = $this->outcomeIn(new BootedConsole($workspace, $cache));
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
        $routes = $console->routes();

        if (is_string($routes)) {
            return $routes;
        }

        $classOfService = $console->classOfService();

        if (is_string($classOfService)) {
            return $classOfService;
        }

        $controllers = new RouteNamesFollowUseCases($classOfService, [], [])->controllerNamesIn($routes);
        $reflected = $console->reflectedNamesOf($controllers);

        if (null === $reflected) {
            return 'the controllers\' classes could not be reflected in the booted console, so their declared spelling cannot be read';
        }

        return new RouteNamesFollowUseCases($classOfService, $reflected['classes'], $reflected['functions'])->findingsIn($routes);
    }
}
