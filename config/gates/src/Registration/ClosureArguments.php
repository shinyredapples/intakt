<?php

declare(strict_types=1);

namespace Intakt\Gates\Registration;

use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Param;
use PhpParser\NodeFinder;

final readonly class ClosureArguments
{
    // Because a closure is called through the variable it was assigned to or right where it is written.
    /**
     * @param array<Node> $statements
     *
     * @return list<ClosureArgument>
     */
    public function in(array $statements, Assignments $assignments): array
    {
        $arguments = [];

        foreach (new NodeFinder()->findInstanceOf($statements, FuncCall::class) as $call) {
            $closure = $call->isFirstClassCallable() ? null : $this->closureCalledBy($call, $assignments);
            $arguments = null === $closure ? $arguments : [...$arguments, ...$this->argumentsOf($call, $closure)];
        }

        return $arguments;
    }

    private function closureCalledBy(FuncCall $call, Assignments $assignments): Closure|ArrowFunction|null
    {
        $called = $call->name instanceof Expr ? $assignments->valueOf($call->name) : null;

        return $called instanceof Closure || $called instanceof ArrowFunction ? $called : null;
    }

    /**
     * @return list<ClosureArgument>
     */
    private function argumentsOf(FuncCall $call, Closure|ArrowFunction $closure): array
    {
        $arguments = [];

        foreach ($call->getArgs() as $position => $argument) {
            $parameter = $argument->unpack ? null : $this->parameterTaking($closure, $argument, $position);

            if (null !== $parameter) {
                $arguments[] = new ClosureArgument($argument->value, $closure, $parameter);
            }
        }

        return $arguments;
    }

    // Because PHP binds an argument to a closure's parameter by position or by name; a variadic parameter collects several, so it is not followed.
    private function parameterTaking(Closure|ArrowFunction $closure, Arg $argument, int $position): ?string
    {
        $name = $argument->name?->toString();
        $parameter = null === $name ? $closure->params[$position] ?? null : array_find($closure->params, static fn (Param $parameter): bool => $parameter->var instanceof Variable && $name === $parameter->var->name);

        return null !== $parameter && !$parameter->variadic && $parameter->var instanceof Variable && is_string($parameter->var->name) ? $parameter->var->name : null;
    }
}
