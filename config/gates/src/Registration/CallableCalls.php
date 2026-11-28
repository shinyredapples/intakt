<?php

declare(strict_types=1);

namespace Intakt\Gates\Registration;

use PhpParser\Node\Identifier;
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Param;
use PhpParser\NodeFinder;

// Because a config file may take ->controller(...), ->defaults(...) or ->tag(...) as a first-class callable and call it later, that call is read as the method call it stands for.
final readonly class CallableCalls
{
    private const array REGISTERING_METHODS = ['controller', 'defaults', 'tag'];

    public function __construct(private PhpNodes $nodes)
    {
    }

    // Because the callable is called where the file calls the variable that holds it, or where a closure of the file calls the parameter it was handed as.
    /**
     * @param array<Node> $statements
     *
     * @return list<MethodCall|NullsafeMethodCall>
     */
    public function callsIn(array $statements, Assignments $assignments): array
    {
        $calls = [];

        foreach ($this->variableCallsIn($statements) as $call) {
            $calls = [...$calls, ...$this->standingFor($this->registeringCallableIn($assignments->lastBefore($this->variableNameOf($call), $call)?->expr), [$call])];
        }

        foreach ($this->closureArgumentsIn($statements, $assignments) as [$value, $closure, $parameter]) {
            $calls = [...$calls, ...$this->standingFor($this->registeringCallableIn($assignments->valueOf($value)), $this->parameterCallsIn($closure, $parameter))];
        }

        return $calls;
    }

    // Because only a callable the file calls itself can be followed (through a variable, or as the parameter of a closure of the file that only calls it); one handed to other code registers what the gate cannot see.
    /**
     * @param array<Node> $statements
     *
     * @return list<MethodCall|NullsafeMethodCall>
     */
    public function handedOnIn(array $statements, Assignments $assignments): array
    {
        $called = array_map($this->variableNameOf(...), $this->variableCallsIn($statements));
        $followed = array_values(array_filter($this->closureArgumentsIn($statements, $assignments), fn (array $argument): bool => $this->isOnlyCalledIn($argument[1], $argument[2])));
        $handedOn = [];

        foreach (new NodeFinder()->find($statements, fn (Node $node): bool => null !== $this->registeringCallableIn($node)) as $callable) {
            if (!$callable instanceof MethodCall && !$callable instanceof NullsafeMethodCall) {
                continue;
            }

            $variable = $assignments->variableHolding($callable);
            $isFollowed = null === $variable ? array_any($followed, static fn (array $argument): bool => $callable === $argument[0]) : !$this->isUsedUncalled($statements, $variable, $called, $followed);

            if (!$isFollowed) {
                $handedOn[] = $callable;
            }
        }

        return $handedOn;
    }

    /**
     * @param array<Node> $statements
     *
     * @return list<FuncCall>
     */
    private function variableCallsIn(array $statements): array
    {
        return array_values(array_filter(new NodeFinder()->findInstanceOf($statements, FuncCall::class), fn (FuncCall $call): bool => '' !== $this->variableNameOf($call) && !$call->isFirstClassCallable()));
    }

    private function variableNameOf(FuncCall $call): string
    {
        return $call->name instanceof Variable && is_string($call->name->name) ? $call->name->name : '';
    }

    private function registeringCallableIn(?Node $node): MethodCall|NullsafeMethodCall|null
    {
        $isRegisteringCallable = ($node instanceof MethodCall || $node instanceof NullsafeMethodCall) && $node->isFirstClassCallable() && in_array($this->nodes->methodOf($node), self::REGISTERING_METHODS, true);

        return $isRegisteringCallable ? $node : null;
    }

    /**
     * @param list<FuncCall> $calls
     *
     * @return list<MethodCall|NullsafeMethodCall>
     */
    private function standingFor(MethodCall|NullsafeMethodCall|null $callable, array $calls): array
    {
        return match (true) {
            $callable instanceof NullsafeMethodCall => array_map(static fn (FuncCall $call): NullsafeMethodCall => new NullsafeMethodCall($callable->var, $callable->name, $call->args, $call->getAttributes()), $calls),
            $callable instanceof MethodCall => array_map(static fn (FuncCall $call): MethodCall => new MethodCall($callable->var, $callable->name, $call->args, $call->getAttributes()), $calls),
            default => [],
        };
    }

    // Each argument a call of a closure of the file hands to one of its parameters, by position or by name.
    /**
     * @param array<Node> $statements
     *
     * @return list<array{Expr, Closure|ArrowFunction, string}>
     */
    private function closureArgumentsIn(array $statements, Assignments $assignments): array
    {
        $arguments = [];

        foreach (new NodeFinder()->findInstanceOf($statements, FuncCall::class) as $call) {
            $closure = $call->isFirstClassCallable() ? null : $this->closureCalledBy($call, $assignments);

            if (null === $closure) {
                continue;
            }

            foreach ($call->getArgs() as $position => $argument) {
                $parameter = $argument->unpack ? null : $this->parameterTaking($closure, $argument, $position);

                if (null !== $parameter) {
                    $arguments[] = [$argument->value, $closure, $parameter];
                }
            }
        }

        return $arguments;
    }

    private function closureCalledBy(FuncCall $call, Assignments $assignments): Closure|ArrowFunction|null
    {
        $called = $call->name instanceof Expr ? $assignments->valueOf($call->name) : null;

        return $called instanceof Closure || $called instanceof ArrowFunction ? $called : null;
    }

    private function parameterTaking(Closure|ArrowFunction $closure, Arg $argument, int $position): ?string
    {
        $parameter = $argument->name instanceof Identifier ? array_find($closure->params, static fn (Param $parameter): bool => $parameter->var instanceof Variable && $argument->name?->toString() === $parameter->var->name) : $closure->params[$position] ?? null;

        return null !== $parameter && !$parameter->variadic && $parameter->var instanceof Variable && is_string($parameter->var->name) ? $parameter->var->name : null;
    }

    /**
     * @return list<FuncCall>
     */
    private function parameterCallsIn(Closure|ArrowFunction $closure, string $parameter): array
    {
        return array_values(array_filter(new NodeFinder()->findInstanceOf($closure->getStmts(), FuncCall::class), fn (FuncCall $call): bool => $parameter === $this->variableNameOf($call) && !$call->isFirstClassCallable()));
    }

    private function isOnlyCalledIn(Closure|ArrowFunction $closure, string $parameter): bool
    {
        $uses = count(new NodeFinder()->find($closure->getStmts(), static fn (Node $node): bool => $node instanceof Variable && $parameter === $node->name));

        return $uses === count($this->parameterCallsIn($closure, $parameter));
    }

    // Because the variable then reaches code the gate does not read: every use of it other than its assignment, a direct call and an argument of a closure that only calls it counts.
    /**
     * @param array<Node>                                      $statements
     * @param list<string>                                     $called
     * @param list<array{Expr, Closure|ArrowFunction, string}> $followed
     */
    private function isUsedUncalled(array $statements, string $variable, array $called, array $followed): bool
    {
        $uses = count(new NodeFinder()->find($statements, static fn (Node $node): bool => $node instanceof Variable && $variable === $node->name));
        $assignments = count(new NodeFinder()->find($statements, static fn (Node $node): bool => $node instanceof Assign && $node->var instanceof Variable && $variable === $node->var->name));
        $calls = count(array_filter($called, static fn (string $name): bool => $variable === $name));
        $arguments = count(array_filter($followed, static fn (array $argument): bool => $argument[0] instanceof Variable && $variable === $argument[0]->name));

        return $uses > $assignments + $calls + $arguments;
    }
}
