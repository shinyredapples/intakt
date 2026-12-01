<?php

declare(strict_types=1);

namespace Intakt\Gates\PhpStan;

use PhpParser\Node;
use PhpParser\Node\Stmt\Trait_;
use PhpParser\NodeFinder;
use PHPStan\Analyser\Scope;
use PHPStan\Node\FileNode;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

// PHPStan cannot tell which of two conditional declarations PHP loads, so a rule that reads a trait may judge the wrong one
/**
 * @implements Rule<FileNode>
 */
final readonly class TraitDeclaredOnceRule implements Rule
{
    private RepositoryCode $repositoryCode;

    public function __construct(string $root)
    {
        $this->repositoryCode = new RepositoryCode($root);
    }

    public function getNodeType(): string
    {
        return FileNode::class;
    }

    /**
     * @return list<IdentifierRuleError>
     */
    public function processNode(Node $node, Scope $scope): array
    {
        if (!$this->repositoryCode->contains($scope->getFile())) {
            return [];
        }

        $seen = [];
        $findings = [];

        foreach (new NodeFinder()->findInstanceOf($node->getNodes(), Trait_::class) as $trait) {
            $name = (string) $trait->namespacedName?->toString();

            if (isset($seen[strtolower($name)])) {
                $findings[] = RuleErrorBuilder::message(sprintf('Trait %s is declared more than once in this file: declare it once, or under two names.', $name))->identifier('intakt.traitDeclaredOnce')->line($trait->getStartLine())->build();
            }

            $seen[strtolower($name)] = true;
        }

        return $findings;
    }
}
