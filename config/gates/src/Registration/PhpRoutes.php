<?php

declare(strict_types=1);

namespace Intakt\Gates\Registration;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\Namespace_;
use PhpParser\Node\Stmt\Return_;

final readonly class PhpRoutes
{
    public function __construct(private ApplicationClass $application, private PhpNodes $nodes)
    {
    }

    // Because Symfony reads an array as routes only when a route file returns it, a route is an entry of that array (or of its when@<env> entries), never an array elsewhere in the file.
    /**
     * @param array<Node> $statements
     *
     * @return list<Array_>
     */
    public function routeArraysIn(array $statements): array
    {
        $routes = [];

        foreach ($statements as $statement) {
            $routes = match (true) {
                $statement instanceof Namespace_ => [...$routes, ...$this->routeArraysIn($statement->stmts)],
                $statement instanceof Return_ => [...$routes, ...$this->entriesOf($this->unwrapped($statement->expr))],
                default => $routes,
            };
        }

        return $routes;
    }

    public function inArray(Array_ $route, ServiceClasses $services, Assignments $assignments): ?string
    {
        $controller = $this->nodes->valueOf($route, 'controller') ?? $this->defaultControllerIn($this->nodes->valueOf($route, 'defaults'), $assignments);

        return $this->findingFor($controller, $services, $assignments);
    }

    // Because a config file may keep the controller or the defaults in a variable first, each argument is read through its assignment.
    public function inCall(MethodCall|NullsafeMethodCall $call, ServiceClasses $services, Assignments $assignments): ?string
    {
        return match ($this->nodes->methodOf($call)) {
            'controller' => $this->findingFor($this->nodes->argument($call, 'controller', 0), $services, $assignments),
            'defaults' => $this->findingFor($this->defaultControllerIn($this->nodes->argument($call, 'defaults', 0), $assignments), $services, $assignments),
            default => null,
        };
    }

    // Because Routes::config() returns the array it is given.
    private function unwrapped(?Expr $returned): ?Expr
    {
        if (!$returned instanceof StaticCall && !$returned instanceof FuncCall || $returned->isFirstClassCallable()) {
            return $returned;
        }

        return array_first($returned->getArgs())?->value;
    }

    /**
     * @return list<Array_>
     */
    private function entriesOf(?Expr $routes): array
    {
        if (!$routes instanceof Array_) {
            return [];
        }

        $entries = [];

        foreach ($routes->items as $item) {
            if ($item->value instanceof Array_) {
                $isEnvironment = $item->key instanceof String_ && str_starts_with($item->key->value, YamlRoutes::ENVIRONMENT_PREFIX);
                $entries = $isEnvironment ? [...$entries, ...$this->entriesOf($item->value)] : [...$entries, $item->value];
            }
        }

        return $entries;
    }

    private function defaultControllerIn(?Expr $defaults, Assignments $assignments): ?Expr
    {
        $defaults = $assignments->valueOf($defaults);

        return $defaults instanceof Array_ ? $this->nodes->valueOf($defaults, '_controller') : null;
    }

    private function findingFor(?Expr $controller, ServiceClasses $services, Assignments $assignments): ?string
    {
        $controller = $assignments->valueOf($controller);
        $reference = $this->nodes->referenceIn($controller instanceof Array_ ? $assignments->valueOf(array_first($controller->items)?->value) : $controller);

        if (null === $reference || !$this->application->isNamedBy($services->classOf($reference))) {
            return null;
        }

        return sprintf('route registers %s in config; %s', $services->describe($reference), ApplicationClass::ROUTE_RULE);
    }
}
