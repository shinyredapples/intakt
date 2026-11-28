<?php

declare(strict_types=1);

namespace Intakt\Gates\Registration;

use PhpParser\Node;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\NodeFinder;

// Because a config file may take ->controller(...), ->defaults(...) or ->tag(...) as a first-class callable and call it later, that call is read as the method call it stands for.
final readonly class CallableCalls
{
    private const array REGISTERING_METHODS = ['controller', 'defaults', 'tag'];

    public function __construct(private PhpNodes $nodes, private ClosureArguments $closureArguments)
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

        foreach ($this->closureArguments->in($statements, $assignments) as $argument) {
            $calls = [...$calls, ...$this->standingFor($this->registeringCallableIn($assignments->valueOf($argument->value)), $argument->callsOfParameter())];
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
        $followed = array_values(array_filter($this->closureArguments->in($statements, $assignments), static fn (ClosureArgument $argument): bool => $argument->isOnlyCalled()));
        $followedUses = [...array_map($this->variableNameOf(...), $this->variableCallsIn($statements)), ...$this->variableNamesOf($followed)];
        $handedOn = [];

        foreach ($this->registeringCallablesIn($statements) as $callable) {
            $variable = $assignments->variableHolding($callable);
            $isFollowed = null === $variable ? array_any($followed, static fn (ClosureArgument $argument): bool => $callable === $argument->value) : !$this->isUsedUncalled($statements, $variable, $followedUses);
            $handedOn = $isFollowed ? $handedOn : [...$handedOn, $callable];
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

    /**
     * @param list<ClosureArgument> $arguments
     *
     * @return list<string>
     */
    private function variableNamesOf(array $arguments): array
    {
        $names = [];

        foreach ($arguments as $argument) {
            if ($argument->value instanceof Variable && is_string($argument->value->name)) {
                $names[] = $argument->value->name;
            }
        }

        return $names;
    }

    /**
     * @param array<Node> $statements
     *
     * @return list<MethodCall|NullsafeMethodCall>
     */
    private function registeringCallablesIn(array $statements): array
    {
        $callables = [];

        foreach (new NodeFinder()->find($statements, static fn (Node $node): bool => $node instanceof MethodCall || $node instanceof NullsafeMethodCall) as $node) {
            $callable = $this->registeringCallableIn($node);
            $callables = null === $callable ? $callables : [...$callables, $callable];
        }

        return $callables;
    }

    // Because the variable then reaches code the gate does not read: every use of it other than its assignment and a followed use (a direct call, or an argument of a closure that only calls it) counts.
    /**
     * @param array<Node>  $statements
     * @param list<string> $followedUses
     */
    private function isUsedUncalled(array $statements, string $variable, array $followedUses): bool
    {
        $uses = count(new NodeFinder()->find($statements, static fn (Node $node): bool => $node instanceof Variable && $variable === $node->name));
        $assignments = count(new NodeFinder()->find($statements, static fn (Node $node): bool => $node instanceof Assign && $node->var instanceof Variable && $variable === $node->var->name));

        return $uses > $assignments + count(array_keys($followedUses, $variable, true));
    }
}
