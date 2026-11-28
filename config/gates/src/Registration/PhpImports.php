<?php

declare(strict_types=1);

namespace Intakt\Gates\Registration;

use PhpParser\Node;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\NodeFinder;

// Because a route configurator and a container configurator both load another file through ->import(resource, type), one reader serves route and service files.
final readonly class PhpImports
{
    // Because the kernel configures its routes and its container in the same file, each method imports files of its own kind.
    public const string ROUTES_METHOD = 'configureroutes';

    public const string CONTAINER_METHOD = 'configurecontainer';

    public function __construct(private PhpNodes $nodes)
    {
    }

    /**
     * @param array<Node> $statements
     *
     * @return list<ConfigImport>
     */
    public function in(array $statements): array
    {
        $imports = [];

        foreach (new NodeFinder()->find($statements, static fn (Node $node): bool => $node instanceof MethodCall || $node instanceof NullsafeMethodCall) as $call) {
            $import = $call instanceof MethodCall || $call instanceof NullsafeMethodCall ? $this->importOf($call) : null;

            if ($import instanceof ConfigImport) {
                $imports[] = $import;
            }
        }

        return $imports;
    }

    /**
     * @param array<Node> $statements
     *
     * @return list<ConfigImport>
     */
    public function inKernelMethod(array $statements, string $method): array
    {
        return $this->in(new NodeFinder()->find($statements, static fn (Node $node): bool => $node instanceof ClassMethod && $method === $node->name->toLowerString()));
    }

    private function importOf(MethodCall|NullsafeMethodCall $call): ?ConfigImport
    {
        $resource = 'import' === $this->nodes->methodOf($call) ? $this->nodes->argument($call, 'resource', 0) : null;

        if (!$resource instanceof String_) {
            return null;
        }

        $type = $this->nodes->argument($call, 'type', 1);

        // Because a type the file computes names no file type, such an import is not followed.
        return new ConfigImport($resource->value, $type instanceof String_ ? $type->value : $type);
    }
}
