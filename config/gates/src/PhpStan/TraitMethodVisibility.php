<?php

declare(strict_types=1);

namespace Intakt\Gates\PhpStan;

use PhpParser\Modifiers;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\TraitUse;
use PhpParser\Node\Stmt\TraitUseAdaptation;
use PhpParser\Node\Stmt\TraitUseAdaptation\Alias;
use PhpParser\Node\Stmt\TraitUseAdaptation\Precedence;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use PHPStan\BetterReflection\Reflection\Adapter\ReflectionClass;
use PHPStan\BetterReflection\Reflection\Adapter\ReflectionMethod;

// Read from the source as PHP composes it, because the reflection keeps one visibility per trait method and so gives the original and every alias of it the same one.
/**
 * @phpstan-import-type AliasRecord from TraitAliasCollector
 * @phpstan-import-type Exclusion from TraitAliasCollector
 */
final class TraitMethodVisibility
{
    // A name the source does not settle keeps what the reflection says, so nothing is left out for a file that cannot be read.
    public static function isPublic(ReflectionMethod $method): bool
    {
        $class = $method->getDeclaringClass();
        $visibility = [] === $class->getTraits() ? null : self::visibilitiesOf($class)[strtolower($method->getName())] ?? null;

        return null === $visibility ? $method->isPublic() : 0 !== ($visibility & Modifiers::PUBLIC);
    }

    /**
     * @return array<string, int>
     */
    private static function visibilitiesOf(ReflectionClass $class): array
    {
        $declaration = self::declarationOf($class);
        if (!$declaration instanceof ClassLike) {
            return [];
        }

        $names = [];
        foreach ($declaration->getMethods() as $method) {
            $names[$method->name->toLowerString()] = (self::visibilityIn($method->flags) ?? Modifiers::PUBLIC) | ($method->flags & Modifiers::ABSTRACT);
        }

        return $names + self::broughtBy($class, new TraitCompositionRules(array_map(strval(...), array_keys($names)), ...self::adaptationsIn($declaration)));
    }

    private static function declarationOf(ReflectionClass $class): ?ClassLike
    {
        $file = $class->getFileName();
        $source = is_string($file) && is_file($file) ? file_get_contents($file) : false;
        $nodes = is_string($source) ? new ParserFactory()->createForNewestSupportedVersion()->parse($source) : null;
        $declarations = new NodeFinder()->findInstanceOf(new NodeTraverser(new NameResolver())->traverse($nodes ?? []), ClassLike::class);
        $named = array_filter($declarations, static fn (ClassLike $node): bool => $node->namespacedName?->toString() === $class->getName());
        // PHPStan gives an anonymous class a name of its own that the source lacks, so only its line finds it; a name declared in several branches of a condition is the declaration on the class's line. Two on one line keep the reflection's answer.
        $candidates = [] !== $named ? $named : array_filter($declarations, static fn (ClassLike $node): bool => $node instanceof Class_ && !$node->name instanceof Identifier);
        $found = array_filter($candidates, static fn (ClassLike $node): bool => $node->getStartLine() === $class->getStartLine());

        return 1 === count($found) ? reset($found) : null;
    }

    private static function visibilityIn(?int $modifiers): ?int
    {
        $visibility = ($modifiers ?? 0) & Modifiers::VISIBILITY_MASK;

        return 0 === $visibility ? null : $visibility;
    }

    /**
     * @return array{list<AliasRecord>, list<Exclusion>}
     */
    private static function adaptationsIn(ClassLike $declaration): array
    {
        $adaptations = array_merge([], ...array_map(static fn (TraitUse $use): array => $use->adaptations, $declaration->getTraitUses()));
        $aliases = array_map(
            static fn (Alias $alias): array => ['trait' => $alias->trait?->toString(), 'method' => $alias->method->toString(), 'name' => $alias->newName?->toString(), 'visibility' => ($alias->newModifier ?? 0) & Modifiers::VISIBILITY_MASK, 'line' => $alias->getStartLine()],
            array_values(array_filter($adaptations, static fn (TraitUseAdaptation $adaptation): bool => $adaptation instanceof Alias)),
        );
        $exclusions = array_map(
            static fn (Precedence $precedence): array => array_values(array_map(static fn (Name $left): array => ['trait' => $left->toString(), 'method' => $precedence->method->toString()], $precedence->insteadof)),
            array_values(array_filter($adaptations, static fn (TraitUseAdaptation $adaptation): bool => $adaptation instanceof Precedence)),
        );

        return [$aliases, array_merge([], ...$exclusions)];
    }

    /**
     * @return array<string, int>
     */
    private static function broughtBy(ReflectionClass $class, TraitCompositionRules $rules): array
    {
        $brought = [];
        foreach ($class->getTraits() as $trait) {
            foreach (self::visibilitiesOf($trait) as $name => $visibility) {
                $brought = self::bound($brought, self::namesOf($name, $visibility, $rules->adapted($name, $trait->getName())), $rules);
            }
        }

        return $brought;
    }

    // because PHP copies a method under each alias before its own name, and the first copy of a name stays when several aliases of an abstract method share it.
    /**
     * @param array{aliases: list<AliasRecord>, visibility: int, excluded: bool} $adapted
     *
     * @return array<string, int>
     */
    private static function namesOf(string $method, int $visibility, array $adapted): array
    {
        $abstract = $visibility & Modifiers::ABSTRACT;
        $names = [];
        foreach ($adapted['aliases'] as $alias) {
            $names[strtolower((string) $alias['name'])] ??= (self::visibilityIn($alias['visibility']) ?? $visibility) | $abstract;
        }

        return $adapted['excluded'] ? $names : $names + [$method => (self::visibilityIn($adapted['visibility']) ?? $visibility) | $abstract];
    }

    /**
     * @param array<string, int> $brought
     * @param array<string, int> $names
     *
     * @return array<string, int>
     */
    private static function bound(array $brought, array $names, TraitCompositionRules $rules): array
    {
        foreach ($names as $as => $found) {
            if ($rules->replaces($as, $brought[$as] ?? null, $found)) {
                $brought[$as] = $found;
            }
        }

        return $brought;
    }
}
