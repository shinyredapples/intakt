<?php

declare(strict_types=1);

namespace Intakt\Gates\PhpStan;

use PhpParser\Node;
use PhpParser\Node\Stmt\Trait_;
use PHPStan\Analyser\Scope;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Rules\Rule;
use PHPStan\Type\FileTypeMapper;

// a trait under Contract/ is published code of its module, so it is judged on its own declaration whoever uses it, since PHPStan gives a trait no InClassNode
/**
 * @implements Rule<Trait_>
 */
final readonly class ContractTraitArrayTypeRule implements Rule
{
    private ContractArrayTypeRule $contracts;

    public function __construct(string $root, FileTypeMapper $typeMapper, private ReflectionProvider $reflections)
    {
        $this->contracts = new ContractArrayTypeRule($root, $typeMapper);
    }

    public function getNodeType(): string
    {
        return Trait_::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        return null === $node->namespacedName ? [] : $this->contracts->findingsIn($this->reflections->getClass($node->namespacedName->toString()), $node, $scope->getFile());
    }
}
