<?php

declare(strict_types=1);

namespace Intakt\Gates\Registration;

use PhpParser\Node;
use PhpParser\Node\Expr;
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

    public function __construct(private PhpNodes $nodes)
    {
    }

    /**
     * @param array<Node> $statements
     *
     * @return list<MethodCall|NullsafeMethodCall>
     */
    public function callsIn(array $statements, Assignments $assignments): array
    {
        $calls = [];

        foreach ($this->variableCallsIn($statements) as $call) {
            $callable = $this->registeringCallableIn($assignments->lastBefore($this->variableNameOf($call), $call->getStartLine())?->expr);

            if ($callable instanceof NullsafeMethodCall) {
                $calls[] = new NullsafeMethodCall($callable->var, $callable->name, $call->args, $call->getAttributes());
            } elseif ($callable instanceof MethodCall) {
                $calls[] = new MethodCall($callable->var, $callable->name, $call->args, $call->getAttributes());
            }
        }

        return $calls;
    }

    // Because only a callable kept in a variable that the file calls directly can be followed; one handed to other code registers what the gate cannot see.
    /**
     * @param array<Node> $statements
     *
     * @return list<MethodCall|NullsafeMethodCall>
     */
    public function handedOnIn(array $statements, Assignments $assignments): array
    {
        $called = array_map($this->variableNameOf(...), $this->variableCallsIn($statements));
        $handedOn = [];

        foreach (new NodeFinder()->find($statements, fn (Node $node): bool => null !== $this->registeringCallableIn($node)) as $callable) {
            $variable = $callable instanceof Expr ? $assignments->variableHolding($callable) : null;

            if ((null === $variable || $this->isUsedUncalled($statements, $variable, $called)) && ($callable instanceof MethodCall || $callable instanceof NullsafeMethodCall)) {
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

    // Because the variable then reaches code the gate does not read: every use of it other than its assignment and a direct call counts.
    /**
     * @param array<Node>  $statements
     * @param list<string> $called
     */
    private function isUsedUncalled(array $statements, string $variable, array $called): bool
    {
        $uses = count(new NodeFinder()->find($statements, static fn (Node $node): bool => $node instanceof Variable && $variable === $node->name));
        $assignments = count(new NodeFinder()->find($statements, static fn (Node $node): bool => $node instanceof Assign && $node->var instanceof Variable && $variable === $node->var->name));
        $calls = count(array_filter($called, static fn (string $name): bool => $variable === $name));

        return $uses > $assignments + $calls;
    }
}
