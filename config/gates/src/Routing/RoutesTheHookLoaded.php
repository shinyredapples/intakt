<?php

declare(strict_types=1);

namespace Intakt\Gates\Routing;

use JsonException;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

// Because the console lists the routes its first load gives, while a hook may record the classes and replacements of a later load, the two must name the same routes in the same order with the same path, host and defaults.
final readonly class RoutesTheHookLoaded
{
    // Because the hook never serializes an object, which may serialize to anything and call anything doing so, it lists one as this mark.
    public const string OBJECT = "\0object";

    public function __construct(private mixed $listing)
    {
    }

    public function areThoseListedIn(RouteCollection $routes): bool
    {
        try {
            $loaded = is_string($this->listing) ? json_decode($this->listing, true, 512, JSON_THROW_ON_ERROR) : null;
        } catch (JsonException) {
            return false;
        }

        $listed = array_map(static fn (Route $route): array => [$route->getPath(), $route->getHost(), $route->getDefaults()], $routes->all());

        return $this->matches($listed, $loaded);
    }

    // Because an object the hook loaded is listed only as the mark, it matches whatever the console lists in its place.
    private function matches(mixed $listed, mixed $loaded): bool
    {
        if (self::OBJECT === $loaded) {
            return true;
        }

        if (!is_array($listed) || !is_array($loaded)) {
            return $listed === $loaded;
        }

        return array_keys($listed) === array_keys($loaded) && array_all($listed, fn (mixed $value, int|string $key): bool => $this->matches($value, $loaded[$key]));
    }
}
