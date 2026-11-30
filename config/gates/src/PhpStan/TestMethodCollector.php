<?php

declare(strict_types=1);

namespace Intakt\Gates\PhpStan;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\BetterReflection\Reflection\Adapter\ReflectionMethod;
use PHPStan\Collectors\Collector;
use PHPStan\Node\InClassMethodNode;

/**
 * @implements Collector<InClassMethodNode, array{string, int, string, string, string, bool}>
 */
final readonly class TestMethodCollector implements Collector
{
    private SentenceTestName $names;

    public function __construct()
    {
        $this->names = new SentenceTestName();
    }

    public function getNodeType(): string
    {
        return InClassMethodNode::class;
    }

    /**
     * @return array{string, int, string, string, string, bool}|null
     */
    public function processNode(Node $node, Scope $scope): ?array
    {
        $class = $node->getClassReflection();

        if (!PhpUnitTestMethod::isTestCase($class)) {
            return null;
        }

        $native = $class->getNativeReflection();
        $name = $node->getOriginalNode()->name->toString();

        // because BetterReflection matches a trait qualifier by its exact case, an alias written `LEAF::testGo as testTry` for `trait Leaf` is visited by PHPStan but missing from the class's reflection; TraitAliasCollector judges that alias from the `use` block as written
        if (!$native->hasMethod($name)) {
            return null;
        }

        $method = $native->getMethod($name);

        return $this->isBoundHere($node, $scope, $method) && $this->names->isMisnamedTest($method) ? $this->location($node, $scope, $method) : null;
    }

    // because PHPStan visits an aliased trait method under its alias, where TraitAliasCollector judges both the alias and the trait's own name, and a class that takes the name from another trait with insteadof no longer runs this declaration under it
    private function isBoundHere(InClassMethodNode $node, Scope $scope, ReflectionMethod $method): bool
    {
        $trait = $scope->getTraitReflection()?->getNativeReflection();

        if (null === $trait) {
            return true;
        }

        $name = $method->getName();

        return $trait->hasMethod($name) && $trait->getMethod($name)->getStartLine() === $node->getOriginalNode()->getStartLine() && TraitMethodDeclaration::isSame($method, $trait->getMethod($name));
    }

    /**
     * @return array{string, int, string, string, string, bool}
     */
    private function location(InClassMethodNode $node, Scope $scope, ReflectionMethod $method): array
    {
        $trait = $scope->getTraitReflection();
        $file = $trait?->getFileName() ?? $scope->getFile();

        return [$file, $node->getOriginalNode()->name->getStartLine(), $trait?->getName() ?? $node->getClassReflection()->getName(), $method->getDeclaringClass()->getName(), $method->getName(), $this->names->mayBeProvider($node->getClassReflection(), $method)];
    }
}
