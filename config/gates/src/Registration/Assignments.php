<?php

declare(strict_types=1);

namespace Intakt\Gates\Registration;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\Variable;
use PhpParser\NodeFinder;

// Because a config file may assign a service's configurator to a variable and tag it later, the tag reaches the class through the assignment.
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

    // The last one before the line, because a later assignment does not reach a call above it.
    public function lastBefore(string $variable, int $line): ?Assign
    {
        return array_last(array_filter($this->assignments, static fn (Assign $assign): bool => $assign->var instanceof Variable && $variable === $assign->var->name && $assign->getStartLine() <= $line));
    }

    public function variableHolding(Expr $value): ?string
    {
        $variable = array_find($this->assignments, static fn (Assign $assign): bool => $value === $assign->expr)?->var;

        return $variable instanceof Variable && is_string($variable->name) ? $variable->name : null;
    }
}
