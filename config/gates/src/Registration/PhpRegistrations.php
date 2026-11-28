<?php

declare(strict_types=1);

namespace Intakt\Gates\Registration;

use PhpParser\Node;
use PhpParser\Node\ArrayItem;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Identifier;
use PhpParser\NodeFinder;

final readonly class PhpRegistrations
{
    public function __construct(private PhpRoutes $routes, private PhpCommands $commands, private PhpServiceClasses $serviceClasses, private CallableCalls $callables)
    {
    }

    /**
     * @param array<Node> $statements
     *
     * @return list<string>
     */
    public function in(string $file, array $statements, ServiceClasses $services): array
    {
        $findings = [...$this->inCalls($file, $statements, $services), ...$this->inArrayItems($file, $statements), ...$this->handedOnIn($file, $statements)];

        // Because a tagged service under tagged defaults is found once for its tag and once for the defaults.
        return array_values(array_unique($findings));
    }

    /**
     * @param array<Node> $statements
     *
     * @return list<string>
     */
    public function inRoutes(string $file, array $statements, ServiceClasses $services): array
    {
        $findings = [];

        foreach ($this->routes->routeArraysIn($statements) as $route) {
            $finding = $this->routes->inArray($route, $services);
            $findings = null === $finding ? $findings : [...$findings, sprintf('%s:%d: %s', $file, $route->getStartLine(), $finding)];
        }

        return $findings;
    }

    /**
     * @param array<Node> $statements
     */
    public function serviceClassesIn(array $statements): ServiceClasses
    {
        return $this->serviceClasses->in($statements);
    }

    /**
     * @param array<Node> $statements
     *
     * @return list<RouteImport>
     */
    public function importsIn(array $statements): array
    {
        return $this->routes->importsIn($statements);
    }

    /**
     * @param array<Node> $statements
     *
     * @return list<RouteImport>
     */
    public function kernelImportsIn(array $statements): array
    {
        return $this->routes->kernelImportsIn($statements);
    }

    /**
     * @param array<Node> $statements
     *
     * @return list<string>
     */
    private function inCalls(string $file, array $statements, ServiceClasses $services): array
    {
        $assignments = Assignments::in($statements);
        $calls = [...$this->callsIn($statements), ...$this->callables->callsIn($statements, $assignments)];
        $defaultsTagged = array_any($calls, fn (MethodCall|NullsafeMethodCall $call): bool => $this->commands->tagsTheDefaults($call, $assignments));
        $findings = [];

        foreach ($calls as $call) {
            $finding = $this->routes->inCall($call, $services) ?? $this->commands->inCall($call, $assignments) ?? ($defaultsTagged ? $this->commands->inServiceOfTaggedDefaults($call) : null);
            $findings = null === $finding ? $findings : [...$findings, sprintf('%s:%d: %s', $file, $call->getStartLine(), $finding)];
        }

        return $findings;
    }

    /**
     * @param array<Node> $statements
     *
     * @return list<MethodCall|NullsafeMethodCall>
     */
    private function callsIn(array $statements): array
    {
        return array_values(array_filter(new NodeFinder()->find($statements, static fn (Node $node): bool => $node instanceof MethodCall || $node instanceof NullsafeMethodCall), static fn (Node $node): bool => $node instanceof MethodCall || $node instanceof NullsafeMethodCall));
    }

    /**
     * @param array<Node> $statements
     *
     * @return list<string>
     */
    private function inArrayItems(string $file, array $statements): array
    {
        $findings = [];

        foreach (new NodeFinder()->findInstanceOf($statements, ArrayItem::class) as $item) {
            $finding = $this->commands->inArrayItem($item);
            $findings = null === $finding ? $findings : [...$findings, sprintf('%s:%d: %s', $file, $item->getStartLine(), $finding)];
        }

        return $findings;
    }

    /**
     * @param array<Node> $statements
     *
     * @return list<string>
     */
    private function handedOnIn(string $file, array $statements): array
    {
        $findings = [];

        foreach ($this->callables->handedOnIn($statements, Assignments::in($statements)) as $callable) {
            $method = $callable->name instanceof Identifier ? $callable->name->toString() : '';
            $findings[] = sprintf('%s:%d: hands ->%s(...) on as a callable, so the gate cannot read what it registers; call ->%s() directly', $file, $callable->getStartLine(), $method, $method);
        }

        return $findings;
    }
}
