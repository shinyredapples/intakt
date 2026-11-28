<?php

declare(strict_types=1);

namespace Intakt\Gates\Registration;

use PhpParser\Node;
use PhpParser\Node\ArrayItem;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\NodeFinder;

final readonly class PhpRegistrations
{
    public function __construct(private PhpRoutes $routes, private PhpCommands $commands, private PhpServiceClasses $serviceClasses)
    {
    }

    /**
     * @param array<Node> $statements
     *
     * @return list<string>
     */
    public function in(string $file, array $statements, ServiceClasses $services): array
    {
        $findings = [];
        $assignments = Assignments::in($statements);

        foreach (new NodeFinder()->find($statements, static fn (Node $node): bool => $node instanceof MethodCall || $node instanceof NullsafeMethodCall || $node instanceof ArrayItem || $node instanceof Array_) as $node) {
            $finding = match (true) {
                $node instanceof Array_ => $this->routes->inArray($node, $services),
                $node instanceof ArrayItem => $this->commands->inArrayItem($node),
                $node instanceof MethodCall, $node instanceof NullsafeMethodCall => $this->routes->inCall($node, $services) ?? $this->commands->inCall($node, $assignments),
                default => null,
            };

            if (null !== $finding) {
                $findings[] = sprintf('%s:%d: %s', $file, $node->getStartLine(), $finding);
            }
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
}
