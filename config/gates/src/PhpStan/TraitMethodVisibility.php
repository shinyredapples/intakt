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
use PHPStan\BetterReflection\Reflection\Adapter\ReflectionEnum;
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
        $origin = [] === $class->getTraits() ? null : self::composedOf($class)[strtolower($method->getName())] ?? null;

        return $origin?->isPublic() ?? $method->isPublic();
    }

    // The methods a class has from its own traits and its parents' traits, by lower-case name; several declarations share a name only where the source does not settle which one PHP keeps.
    /**
     * @return array<string, non-empty-list<TraitMethodOrigin>>
     */
    public static function broughtTo(ReflectionClass|ReflectionEnum $class): array
    {
        $brought = [];
        foreach (self::methodsOf($class) as $name => $origin) {
            if ($origin->user instanceof ReflectionClass) {
                $brought[$name][] = $origin;
            }
        }

        foreach (self::unsettledIn($class) as $origin) {
            $brought[strtolower($origin->name)][] = $origin;
        }

        return $brought;
    }

    // Abstract methods come last, because PHP binds the concrete methods of the traits, then the parent's methods, and the abstract ones only where no method has the name.
    /**
     * @return array<string, TraitMethodOrigin>
     */
    private static function methodsOf(ReflectionClass|ReflectionEnum $class): array
    {
        $parent = $class->getParentClass();
        $inherited = $parent instanceof ReflectionClass ? self::methodsOf($parent) : [];

        if ([] === $inherited && [] === $class->getTraits()) {
            return [];
        }

        $user = self::asClass($class);
        $methods = array_map(static fn (TraitMethodOrigin $origin): TraitMethodOrigin => $origin->isDeclaredIn($user) ? $origin : $origin->usedBy($user), self::composedOf($class));
        $late = array_filter($methods, static fn (TraitMethodOrigin $origin): bool => $origin->isAbstract() && $origin->user instanceof ReflectionClass);
        $bound = array_filter($late, static fn (TraitMethodOrigin $origin): bool => !$parent instanceof ReflectionClass || !$parent->hasMethod($origin->name));

        return array_diff_key($methods, $late) + $inherited + $bound;
    }

    // Where no declaration is found, the reflection's answer decides about a concrete method, and each public abstract one counts, because PHP may keep any of them.
    /**
     * @return list<TraitMethodOrigin>
     */
    private static function unsettledIn(ReflectionClass|ReflectionEnum $class): array
    {
        if ([] === $class->getTraits() || self::declarationOf($class) instanceof ClassLike) {
            return [];
        }

        $origins = array_merge([], ...array_map(static fn (ReflectionClass $trait): array => array_values(self::composedOf($trait)), array_values($class->getTraits())));
        $own = self::declaredBy($class);
        $exposed = array_filter($origins, static fn (TraitMethodOrigin $origin): bool => $origin->isPublic() && !isset($own[strtolower($origin->name)]) && ($origin->isAbstract() || ($class->hasMethod($origin->name) && $class->getMethod($origin->name)->isPublic())));

        return array_values(array_map(static fn (TraitMethodOrigin $origin): TraitMethodOrigin => $origin->usedBy(self::asClass($class)), $exposed));
    }

    private static function asClass(ReflectionClass|ReflectionEnum $class): ReflectionClass
    {
        return $class instanceof ReflectionClass ? $class : new ReflectionClass($class->getBetterReflection());
    }

    /**
     * @return array<string, TraitMethodOrigin>
     */
    private static function composedOf(ReflectionClass|ReflectionEnum $class): array
    {
        $declaration = self::declarationOf($class);
        $own = self::declaredBy($class);
        if (!$declaration instanceof ClassLike) {
            return $own;
        }

        return $own + self::broughtBy($class, new TraitCompositionRules(array_map(strval(...), array_keys($own)), ...self::adaptationsIn($declaration)));
    }

    private static function declarationOf(ReflectionClass|ReflectionEnum $class): ?ClassLike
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

    // from the reflection, because it also knows what a class declares whose declaration is not found
    /**
     * @return array<string, TraitMethodOrigin>
     */
    private static function declaredBy(ReflectionClass|ReflectionEnum $class): array
    {
        $own = [];
        foreach ($class->getMethods() as $method) {
            $origin = new TraitMethodOrigin($method->getName(), self::modifiersOf($method), $method, [$method->getName()]);

            if ($origin->declaringName() === $class->getName()) {
                $own[strtolower($method->getName())] = $origin;
            }
        }

        return $own;
    }

    private static function modifiersOf(ReflectionMethod $method): int
    {
        $visibility = match (true) {
            $method->isPublic() => Modifiers::PUBLIC,
            $method->isProtected() => Modifiers::PROTECTED,
            default => Modifiers::PRIVATE,
        };

        return $method->isAbstract() ? $visibility | Modifiers::ABSTRACT : $visibility;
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
     * @return array<string, TraitMethodOrigin>
     */
    private static function broughtBy(ReflectionClass|ReflectionEnum $class, TraitCompositionRules $rules): array
    {
        $brought = [];
        foreach ($class->getTraits() as $trait) {
            foreach (self::composedOf($trait) as $name => $origin) {
                $brought = self::bound($brought, self::namesOf($origin, $trait, $rules->adapted($name, $trait->getName(), $origin->modifiers)), $rules);
            }
        }

        return $brought;
    }

    // because PHP copies a method under each alias before its own name, and the first copy of a name stays when several aliases of an abstract method share it.
    /**
     * @param array{aliases: list<AliasRecord>, visibility: int, excluded: bool} $adapted
     *
     * @return array<string, TraitMethodOrigin>
     */
    private static function namesOf(TraitMethodOrigin $origin, ReflectionClass $trait, array $adapted): array
    {
        $aliases = array_map(static fn (array $alias): string => (string) $alias['name'], $adapted['aliases']);
        $named = $origin->isDeclaredIn($trait) ? $origin->documentedUnder($aliases) : $origin;
        $names = [];
        foreach ($adapted['aliases'] as $alias) {
            $names[strtolower((string) $alias['name'])] ??= $named->under((string) $alias['name'], $alias['visibility']);
        }

        return $adapted['excluded'] ? $names : $names + [strtolower($origin->name) => $named->under($origin->name, $adapted['visibility'])];
    }

    /**
     * @param array<string, TraitMethodOrigin> $brought
     * @param array<string, TraitMethodOrigin> $names
     *
     * @return array<string, TraitMethodOrigin>
     */
    private static function bound(array $brought, array $names, TraitCompositionRules $rules): array
    {
        foreach ($names as $as => $found) {
            if ($rules->replaces($as, ($brought[$as] ?? null)?->modifiers, $found->modifiers)) {
                $brought[$as] = $found;
            }
        }

        return $brought;
    }
}
