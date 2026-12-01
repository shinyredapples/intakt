<?php

declare(strict_types=1);

namespace Intakt\Tests\Gates;

use Intakt\Gates\PhpStan\ContractArrayTypeRule;
use Intakt\Gates\PhpStan\ContractTraitArrayTypeRule;
use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;

// because PHPStan's CompositeRule takes rules of one node type only, and these two report on different nodes
/**
 * @implements Rule<Node>
 */
final readonly class ContractArrayRules implements Rule
{
    public function __construct(private ContractArrayTypeRule $classes, private ContractTraitArrayTypeRule $traits)
    {
    }

    public function getNodeType(): string
    {
        return Node::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        if ($node instanceof ($this->classes->getNodeType())) {
            return $this->classes->processNode($node, $scope);
        }

        return $node instanceof ($this->traits->getNodeType()) ? $this->traits->processNode($node, $scope) : [];
    }
}
