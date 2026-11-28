<?php

declare(strict_types=1);

namespace Intakt\Gates\Registration;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\Variable;
use PhpParser\NodeFinder;

// Because a config file may assign a service's configurator, a class name or a callable to a variable and use it later, the use reaches the value through the assignment.
final readonly class Assignments
{
    /**
     * @param list<Assign> $assignments
     */
    private function __construct(private array $assignments)
    {
    }

    /**
     * @param array<Node> $statements
     */
    public static function in(array $statements): self
    {
        return new self(array_values(array_filter(new NodeFinder()->findInstanceOf($statements, Assign::class), static fn (Assign $assign): bool => $assign->var instanceof Variable && is_string($assign->var->name))));
    }

    // The last one that ends before the use, because neither a later assignment nor the one the use sits in ($command = $command->autowire()) reaches it.
    public function lastBefore(string $variable, Node $use): ?Assign
    {
        return array_last(array_filter($this->assignments, static fn (Assign $assign): bool => $assign->var instanceof Variable && $variable === $assign->var->name && $assign->getEndFilePos() < $use->getStartFilePos()));
    }

    // Because each assignment followed ends before the variable it explains, the walk always ends.
    public function valueOf(?Expr $value): ?Expr
    {
        while ($value instanceof Variable && is_string($value->name)) {
            $assigned = $this->lastBefore($value->name, $value);

            if (!$assigned instanceof Assign) {
                return $value;
            }

            $value = $assigned->expr;
        }

        return $value;
    }

    public function variableHolding(Expr $value): ?string
    {
        $variable = array_find($this->assignments, static fn (Assign $assign): bool => $value === $assign->expr)?->var;

        return $variable instanceof Variable && is_string($variable->name) ? $variable->name : null;
    }
}
