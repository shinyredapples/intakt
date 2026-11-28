<?php

declare(strict_types=1);

namespace Intakt\Gates\Registration;

// Because a route may name its controller by a service ID, the class behind that ID decides whether the route registers an Intakt controller.
final readonly class ServiceClasses
{
    private const string METHOD_SEPARATOR = '::';

    /**
     * @param array<string, string> $classes service ID => class
     * @param array<string, string> $aliases service ID => the service ID it aliases
     */
    public function __construct(private array $classes = [], private array $aliases = [])
    {
    }

    public function and(self $other): self
    {
        return new self([...$this->classes, ...$other->classes], [...$this->aliases, ...$other->aliases]);
    }

    // The controller itself when it names no known service, so a class or Class::method reference stays as it is.
    public function classOf(string $controller): string
    {
        $named = explode(self::METHOD_SEPARATOR, $controller, 2)[0];
        $id = $named;
        $seen = [];

        while (isset($this->aliases[$id]) && !isset($seen[$id])) {
            $seen[$id] = true;
            $id = $this->aliases[$id];
        }

        return $this->classes[$id] ?? ($id === $named ? $controller : $id);
    }

    public function describe(string $controller): string
    {
        $class = $this->classOf($controller);

        return $class === $controller ? $controller : sprintf('%s (service of %s)', $controller, $class);
    }
}
