<?php

declare(strict_types=1);

namespace Intakt\Gates\Registration;

use PhpParser\Error;
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\ArrayItem;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;

final readonly class PhpRegistrations
{
    // Because a route array is told apart from any other array holding a controller key by its path, or by the resource it imports.
    private const array ROUTE_KEYS = ['path', 'resource'];

    // The calls that name the class of the service a chain configures, with the name and position of that argument.
    private const array CLASS_ARGUMENTS = ['set' => ['class', 1], 'load' => ['namespace', 0], 'instanceof' => ['fqcn', 0]];

    // Because the kernel configures its container in the same file, only its configureRoutes() imports route files.
    private const string ROUTES_METHOD = 'configureroutes';

    public function __construct(private ApplicationClass $application)
    {
    }

    /**
     * @return array<Node>
     *
     * @throws Error
     */
    public function parsed(string $code): array
    {
        $statements = new ParserFactory()->createForHostVersion()->parse($code) ?? [];

        // Because a class is written through its import, its alias or a group import, only the resolved name says which class it is.
        return new NodeTraverser(new NameResolver())->traverse($statements);
    }

    /**
     * @param array<Node> $statements
     *
     * @return list<string>
     */
    public function in(string $file, array $statements, ServiceClasses $services): array
    {
        $findings = [];
        $assignments = $this->assignmentsIn($statements);

        foreach (new NodeFinder()->find($statements, static fn (Node $node): bool => $node instanceof MethodCall || $node instanceof NullsafeMethodCall || $node instanceof ArrayItem || $node instanceof Array_) as $node) {
            $finding = match (true) {
                $node instanceof Array_ => $this->routeArrayFinding($node, $services),
                $node instanceof ArrayItem => $this->serviceArrayFinding($node),
                $node instanceof MethodCall, $node instanceof NullsafeMethodCall => $this->callFinding($node, $services, $assignments),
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
        $classes = [];
        $aliases = [];

        foreach (new NodeFinder()->find($statements, static fn (Node $node): bool => $node instanceof MethodCall || $node instanceof NullsafeMethodCall || $node instanceof ArrayItem) as $node) {
            if ($node instanceof ArrayItem) {
                $id = $this->referenceIn($node->key);
                $class = $node->value instanceof Array_ ? $this->referenceIn($this->valueOf($node->value, 'class')) : null;
                $alias = $node->value instanceof Array_ ? $this->referenceIn($this->valueOf($node->value, 'alias')) : null;
            } elseif ($node instanceof MethodCall || $node instanceof NullsafeMethodCall) {
                $method = $this->methodOf($node);
                $id = in_array($method, ['set', 'alias'], true) ? $this->referenceIn($this->argument($node, 'id', 0)) : null;
                $class = 'set' === $method ? $this->referenceIn($this->argument($node, 'class', 1)) : null;
                $alias = 'alias' === $method ? $this->referenceIn($this->argument($node, 'referencedId', 1)) : null;
            } else {
                continue;
            }

            if (null !== $id && null !== $class) {
                $classes[$id] = $class;
            }

            if (null !== $id && null !== $alias) {
                $aliases[$id] = $alias;
            }
        }

        return new ServiceClasses($classes, $aliases);
    }

    /**
     * @param array<Node> $statements
     *
     * @return list<RouteImport>
     */
    public function importsIn(array $statements, bool $isKernel): array
    {
        $finder = new NodeFinder();
        $scopes = $isKernel ? $finder->find($statements, static fn (Node $node): bool => $node instanceof ClassMethod && self::ROUTES_METHOD === $node->name->toLowerString()) : $statements;
        $imports = [];

        foreach ($finder->find($scopes, static fn (Node $node): bool => ($node instanceof MethodCall || $node instanceof NullsafeMethodCall) && !$node->isFirstClassCallable()) as $call) {
            $resource = $call instanceof MethodCall || $call instanceof NullsafeMethodCall ? $this->importedResource($call) : null;

            if ($resource instanceof RouteImport) {
                $imports[] = $resource;
            }
        }

        return $imports;
    }

    private function importedResource(MethodCall|NullsafeMethodCall $call): ?RouteImport
    {
        $resource = 'import' === $this->methodOf($call) ? $this->argument($call, 'resource', 0) : null;

        if (!$resource instanceof String_) {
            return null;
        }

        $type = $this->argument($call, 'type', 1);

        // A type the file computes stays an expression, which names no file type, so the import is not followed.
        return new RouteImport($resource->value, $type instanceof String_ ? $type->value : $type);
    }

    /**
     * @param array<Node> $statements
     *
     * @return list<Assign>
     */
    private function assignmentsIn(array $statements): array
    {
        return array_values(array_filter(new NodeFinder()->findInstanceOf($statements, Assign::class), static fn (Assign $assign): bool => $assign->var instanceof Variable && is_string($assign->var->name)));
    }

    private function routeArrayFinding(Array_ $route, ServiceClasses $services): ?string
    {
        if (!array_any(self::ROUTE_KEYS, fn (string $key): bool => $this->valueOf($route, $key) instanceof Expr)) {
            return null;
        }

        $defaults = $this->valueOf($route, 'defaults');
        $controller = $this->valueOf($route, 'controller') ?? ($defaults instanceof Array_ ? $this->valueOf($defaults, '_controller') : null);

        return $this->routeFinding($this->referenceIn($controller), $services);
    }

    private function routeFinding(?string $controller, ServiceClasses $services): ?string
    {
        if (null === $controller || !$this->application->isNamedBy($services->classOf($controller))) {
            return null;
        }

        return sprintf('route registers %s in config; %s', $services->describe($controller), ApplicationClass::ROUTE_RULE);
    }

    private function serviceArrayFinding(ArrayItem $item): ?string
    {
        if (!$item->value instanceof Array_ || !$this->tagsACommand($item->value)) {
            return null;
        }

        $class = $this->referenceIn($this->valueOf($item->value, 'class')) ?? $this->referenceIn($item->key);

        return $this->application->isNamedBy($class) ? sprintf('service registers %s as a console command in config; %s', $class, ApplicationClass::COMMAND_RULE) : null;
    }

    /**
     * @param list<Assign> $assignments
     */
    private function callFinding(MethodCall|NullsafeMethodCall $call, ServiceClasses $services, array $assignments): ?string
    {
        // Because ->controller(...) only takes the method as a closure, it names no controller yet.
        if ($call->isFirstClassCallable()) {
            return null;
        }

        return match ($this->methodOf($call)) {
            'controller' => $this->routeFinding($this->referenceIn($this->argument($call, 'controller', 0)), $services),
            'defaults' => $this->defaultsFinding($this->argument($call, 'defaults', 0), $services),
            'tag' => ApplicationClass::COMMAND_TAG === $this->referenceIn($this->argument($call, 'name', 0)) ? $this->commandFinding($call, $assignments) : null,
            default => null,
        };
    }

    private function defaultsFinding(?Expr $defaults, ServiceClasses $services): ?string
    {
        return $defaults instanceof Array_ ? $this->routeFinding($this->referenceIn($this->valueOf($defaults, '_controller')), $services) : null;
    }

    /**
     * @param list<Assign> $assignments
     */
    private function commandFinding(MethodCall|NullsafeMethodCall $tag, array $assignments): ?string
    {
        $class = $this->serviceClassOf($tag->var, $tag->getStartLine(), $assignments, []);

        return $this->application->isNamedBy($class) ? sprintf('service registers %s as a console command in config; %s', $class, ApplicationClass::COMMAND_RULE) : null;
    }

    /**
     * Follows the chain a tag closes back to the set(), load() or instanceof() call that names the service's class, through the variable it was assigned to.
     *
     * @param list<Assign>        $assignments
     * @param array<string, true> $followed
     */
    private function serviceClassOf(Expr $chain, int $line, array $assignments, array $followed): ?string
    {
        while ($chain instanceof MethodCall || $chain instanceof NullsafeMethodCall) {
            $method = $this->methodOf($chain);

            if (null !== $method && isset(self::CLASS_ARGUMENTS[$method]) && !$chain->isFirstClassCallable()) {
                [$name, $position] = self::CLASS_ARGUMENTS[$method];

                // Because set('Foo') without a class defines the service of class Foo.
                return $this->referenceIn($this->argument($chain, $name, $position) ?? ('set' === $method ? $this->argument($chain, 'id', 0) : null));
            }

            $chain = $chain->var;
        }

        if (!$chain instanceof Variable || !is_string($chain->name) || isset($followed[$chain->name])) {
            return null;
        }

        $name = $chain->name;
        // The last assignment before the call, because a later one does not reach it.
        $assigned = array_last(array_filter($assignments, static fn (Assign $assign): bool => $assign->var instanceof Variable && $name === $assign->var->name && $assign->getStartLine() <= $line));

        return null === $assigned ? null : $this->serviceClassOf($assigned->expr, $assigned->getStartLine(), $assignments, [...$followed, $name => true]);
    }

    private function methodOf(MethodCall|NullsafeMethodCall $call): ?string
    {
        return $call->name instanceof Identifier ? $call->name->toLowerString() : null;
    }

    // Because a controller is a class, a Class::method string or a [class, method] list.
    private function referenceIn(?Expr $value): ?string
    {
        return match (true) {
            $value instanceof ClassConstFetch && $value->class instanceof Name && $value->name instanceof Identifier && 'class' === $value->name->toLowerString() => $value->class->toString(),
            $value instanceof String_ => $value->value,
            $value instanceof Array_ => $this->referenceIn(array_first($value->items)?->value),
            default => null,
        };
    }

    // Because Symfony takes a tag as its name, as a map with a name key, or as a map keyed by its name.
    private function tagsACommand(Array_ $definition): bool
    {
        $tags = $this->valueOf($definition, 'tags');

        return $tags instanceof Array_ && array_any($tags->items, fn (ArrayItem $tag): bool => ApplicationClass::COMMAND_TAG === $this->referenceIn($tag->value)
            || ($tag->value instanceof Array_ && (ApplicationClass::COMMAND_TAG === $this->referenceIn($this->valueOf($tag->value, 'name')) || $this->valueOf($tag->value, ApplicationClass::COMMAND_TAG) instanceof Expr)));
    }

    private function valueOf(Array_ $array, string $key): ?Expr
    {
        return array_find($array->items, static fn (ArrayItem $item): bool => $item->key instanceof String_ && $key === $item->key->value)?->value;
    }

    private function argument(MethodCall|NullsafeMethodCall $call, string $name, int $position): ?Expr
    {
        if ($call->isFirstClassCallable()) {
            return null;
        }

        $arguments = $call->getArgs();
        $named = array_find($arguments, static fn (Arg $argument): bool => $argument->name?->toString() === $name);

        if (null !== $named) {
            return $named->value;
        }

        $positional = $arguments[$position] ?? null;

        return null !== $positional && null === $positional->name ? $positional->value : null;
    }
}
