<?php

declare(strict_types=1);

namespace Intakt\Gates\Registration;

use PhpParser\Node;
use PhpParser\Node\ArrayItem;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\NodeFinder;

final readonly class PhpServiceClasses
{
    public function __construct(private PhpNodes $nodes)
    {
    }

    /**
     * @param array<Node> $statements
     */
    public function in(array $statements): ServiceClasses
    {
        $services = new ServiceClasses();

        foreach (new NodeFinder()->find($statements, static fn (Node $node): bool => $node instanceof MethodCall || $node instanceof NullsafeMethodCall || $node instanceof ArrayItem) as $node) {
            $services = match (true) {
                $node instanceof ArrayItem => $services->and($this->ofArrayItem($node)),
                $node instanceof MethodCall, $node instanceof NullsafeMethodCall => $services->and($this->ofCall($node)),
                default => $services,
            };
        }

        return $services;
    }

    private function ofArrayItem(ArrayItem $item): ServiceClasses
    {
        $id = $this->nodes->referenceIn($item->key);

        if (null === $id || !$item->value instanceof Array_) {
            return new ServiceClasses();
        }

        return $this->ofService($id, $this->nodes->referenceIn($this->nodes->valueOf($item->value, 'class')), $this->nodes->referenceIn($this->nodes->valueOf($item->value, 'alias')));
    }

    private function ofCall(MethodCall|NullsafeMethodCall $call): ServiceClasses
    {
        $method = $this->nodes->methodOf($call);

        if ('class' === $method) {
            return $this->ofClassCall($call);
        }

        $id = in_array($method, ['set', 'alias'], true) ? $this->nodes->referenceIn($this->nodes->argument($call, 'id', 0)) : null;

        if (null === $id) {
            return new ServiceClasses();
        }

        $target = $this->nodes->referenceIn($this->nodes->argument($call, 'set' === $method ? 'class' : 'referencedId', 1));

        return 'set' === $method ? $this->ofService($id, $target, null) : $this->ofService($id, null, $target);
    }

    // Because ->class() gives the class of the service the nearest set() before it in the chain defines.
    private function ofClassCall(MethodCall|NullsafeMethodCall $call): ServiceClasses
    {
        $set = $call->var;

        while (($set instanceof MethodCall || $set instanceof NullsafeMethodCall) && 'set' !== $this->nodes->methodOf($set)) {
            $set = $set->var;
        }

        $id = $set instanceof MethodCall || $set instanceof NullsafeMethodCall ? $this->nodes->referenceIn($this->nodes->argument($set, 'id', 0)) : null;
        $class = $this->nodes->referenceIn($this->nodes->argument($call, 'class', 0));

        return null === $id ? new ServiceClasses() : $this->ofService($id, $class, null);
    }

    private function ofService(string $id, ?string $class, ?string $alias): ServiceClasses
    {
        return new ServiceClasses(null === $class ? [] : [$id => $class], null === $alias ? [] : [$id => $alias]);
    }
}
