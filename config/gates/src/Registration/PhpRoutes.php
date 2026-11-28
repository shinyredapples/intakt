<?php

declare(strict_types=1);

namespace Intakt\Gates\Registration;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\NodeFinder;

final readonly class PhpRoutes
{
    // Because a route array is told apart from any other array holding a controller key by its path, or by the resource it imports.
    private const array ROUTE_KEYS = ['path', 'resource'];

    // Because the kernel configures its container in the same file, only its configureRoutes() imports route files.
    private const string ROUTES_METHOD = 'configureroutes';

    public function __construct(private ApplicationClass $application, private PhpNodes $nodes)
    {
    }

    public function inArray(Array_ $route, ServiceClasses $services): ?string
    {
        if (!array_any(self::ROUTE_KEYS, fn (string $key): bool => $this->nodes->valueOf($route, $key) instanceof Expr)) {
            return null;
        }

        return $this->findingFor($this->nodes->valueOf($route, 'controller') ?? $this->defaultControllerIn($this->nodes->valueOf($route, 'defaults')), $services);
    }

    public function inCall(MethodCall|NullsafeMethodCall $call, ServiceClasses $services): ?string
    {
        return match ($this->nodes->methodOf($call)) {
            'controller' => $this->findingFor($this->nodes->argument($call, 'controller', 0), $services),
            'defaults' => $this->findingFor($this->defaultControllerIn($this->nodes->argument($call, 'defaults', 0)), $services),
            default => null,
        };
    }

    /**
     * @param array<Node> $statements
     *
     * @return list<RouteImport>
     */
    public function importsIn(array $statements): array
    {
        $imports = [];

        foreach (new NodeFinder()->find($statements, static fn (Node $node): bool => $node instanceof MethodCall || $node instanceof NullsafeMethodCall) as $call) {
            $import = $call instanceof MethodCall || $call instanceof NullsafeMethodCall ? $this->importOf($call) : null;

            if ($import instanceof RouteImport) {
                $imports[] = $import;
            }
        }

        return $imports;
    }

    /**
     * @param array<Node> $statements
     *
     * @return list<RouteImport>
     */
    public function kernelImportsIn(array $statements): array
    {
        return $this->importsIn(new NodeFinder()->find($statements, static fn (Node $node): bool => $node instanceof ClassMethod && self::ROUTES_METHOD === $node->name->toLowerString()));
    }

    private function findingFor(?Expr $controller, ServiceClasses $services): ?string
    {
        $reference = $this->nodes->referenceIn($controller);

        if (null === $reference || !$this->application->isNamedBy($services->classOf($reference))) {
            return null;
        }

        return sprintf('route registers %s in config; %s', $services->describe($reference), ApplicationClass::ROUTE_RULE);
    }

    private function defaultControllerIn(?Expr $defaults): ?Expr
    {
        return $defaults instanceof Array_ ? $this->nodes->valueOf($defaults, '_controller') : null;
    }

    private function importOf(MethodCall|NullsafeMethodCall $call): ?RouteImport
    {
        $resource = 'import' === $this->nodes->methodOf($call) ? $this->nodes->argument($call, 'resource', 0) : null;

        if (!$resource instanceof String_) {
            return null;
        }

        $type = $this->nodes->argument($call, 'type', 1);

        // Because a type the file computes names no file type, such an import is not followed.
        return new RouteImport($resource->value, $type instanceof String_ ? $type->value : $type);
    }
}
