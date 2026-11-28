<?php

declare(strict_types=1);

namespace Intakt\Gates\Registration;

use PhpParser\Error;
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\ArrayItem;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\String_;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;

final readonly class PhpRegistrations
{
    private const array CONTROLLER_KEYS = ['controller', '_controller'];

    public function __construct(private ApplicationClass $application)
    {
    }

    /**
     * @return list<string>
     *
     * @throws Error
     */
    public function in(string $file, string $code): array
    {
        $findings = [];

        foreach (new NodeFinder()->find($this->resolvedStatements($code), static fn (Node $node): bool => $node instanceof MethodCall || $node instanceof NullsafeMethodCall || $node instanceof ArrayItem) as $node) {
            $finding = match (true) {
                $node instanceof ArrayItem => $this->itemFinding($node),
                $node instanceof MethodCall, $node instanceof NullsafeMethodCall => $this->callFinding($node),
                default => null,
            };

            if (null !== $finding) {
                $findings[] = sprintf('%s:%d: %s', $file, $node->getStartLine(), $finding);
            }
        }

        return $findings;
    }

    /**
     * @return array<Node>
     */
    private function resolvedStatements(string $code): array
    {
        $statements = new ParserFactory()->createForHostVersion()->parse($code) ?? [];

        // Because a class is written through its import, its alias or a group import, only the resolved name says which class it is.
        return new NodeTraverser(new NameResolver())->traverse($statements);
    }

    private function itemFinding(ArrayItem $item): ?string
    {
        $key = $item->key instanceof String_ ? $item->key->value : null;
        $controller = $this->referenceIn($item->value);

        if (in_array($key, self::CONTROLLER_KEYS, true) && $this->application->isNamedBy($controller)) {
            return sprintf('route registers %s in config; %s', $controller, ApplicationClass::ROUTE_RULE);
        }

        if (!$item->value instanceof Array_ || !$this->tagsACommand($item->value)) {
            return null;
        }

        $class = $this->referenceIn($this->valueOf($item->value, 'class')) ?? $this->referenceIn($item->key);

        return $this->application->isNamedBy($class) ? sprintf('service registers %s as a console command in config; %s', $class, ApplicationClass::COMMAND_RULE) : null;
    }

    private function callFinding(MethodCall|NullsafeMethodCall $call): ?string
    {
        $method = $call->name instanceof Identifier ? $call->name->toLowerString() : null;

        if ('controller' === $method) {
            $controller = $this->referenceIn($this->argument($call, 'controller'));

            return $this->application->isNamedBy($controller) ? sprintf('route registers %s in config; %s', $controller, ApplicationClass::ROUTE_RULE) : null;
        }

        if ('tag' !== $method || ApplicationClass::COMMAND_TAG !== $this->referenceIn($this->argument($call, 'name'))) {
            return null;
        }

        $class = $this->applicationClassInChain($call->var);

        return null === $class ? null : sprintf('service registers %s as a console command in config; %s', $class, ApplicationClass::COMMAND_RULE);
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

    private function argument(MethodCall|NullsafeMethodCall $call, string $name): ?Expr
    {
        $arguments = $call->getArgs();
        $named = array_find($arguments, static fn (Arg $argument): bool => $argument->name?->toString() === $name);

        if (null !== $named) {
            return $named->value;
        }

        $first = $arguments[0] ?? null;

        return null !== $first && null === $first->name ? $first->value : null;
    }

    // Because the tag closes a chain such as $services->set('id', Foo::class)->autowire()->tag(...), the class is one of the calls it closes.
    private function applicationClassInChain(Expr $chain): ?string
    {
        while ($chain instanceof MethodCall || $chain instanceof NullsafeMethodCall) {
            foreach ($chain->getArgs() as $argument) {
                $reference = $this->referenceIn($argument->value);

                if ($this->application->isNamedBy($reference)) {
                    return $reference;
                }
            }

            $chain = $chain->var;
        }

        return null;
    }
}
