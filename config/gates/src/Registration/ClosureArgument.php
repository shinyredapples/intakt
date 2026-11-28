<?php

declare(strict_types=1);

namespace Intakt\Gates\Registration;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\NodeFinder;

// Because a config file may hand a callable to a closure of its own, the closure's calls of the receiving parameter are where the callable is called.
final readonly class ClosureArgument
{
    public function __construct(public Expr $value, private Closure|ArrowFunction $closure, private string $parameter)
    {
    }

    /**
     * @return list<FuncCall>
     */
    public function callsOfParameter(): array
    {
        return array_values(array_filter(new NodeFinder()->findInstanceOf($this->closure->getStmts(), FuncCall::class), fn (FuncCall $call): bool => $call->name instanceof Variable && $this->parameter === $call->name->name && !$call->isFirstClassCallable()));
    }

    // Because any other use of the parameter hands the callable on to code the gate does not read.
    public function isOnlyCalled(): bool
    {
        $uses = count(new NodeFinder()->find($this->closure->getStmts(), fn (Node $node): bool => $node instanceof Variable && $this->parameter === $node->name));

        return $uses === count($this->callsOfParameter());
    }
}
