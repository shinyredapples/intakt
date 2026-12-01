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

        $adaptations = array_merge([], ...array_map(static fn (TraitUse $use): array => $use->adaptations, $declaration->getTraitUses()));
        $names = [];
        foreach ($declaration->getMethods() as $method) {
            $names[$method->name->toLowerString()] = (self::visibilityIn($method->flags) ?? Modifiers::PUBLIC) | ($method->flags & Modifiers::ABSTRACT);
        }

        $brought = [];
        foreach ($class->getTraits() as $trait) {
            foreach (self::visibilitiesOf($trait) as $name => $visibility) {
                foreach (self::namesOf($name, $visibility, self::about($adaptations, strtolower($trait->getName()), $name)) as $as => $found) {
                    // PHP lets a concrete method win over an abstract one of the same name, whatever the visibilities, and otherwise keeps the first declaration.
                    $brought[$as] = self::composed($brought[$as] ?? null, $found);
                }
            }
        }

        return $names + $brought;
    }

    private static function declarationOf(ReflectionClass $class): ?ClassLike
    {
        $file = $class->getFileName();
        $source = is_string($file) && is_file($file) ? file_get_contents($file) : false;
        $nodes = is_string($source) ? new ParserFactory()->createForNewestSupportedVersion()->parse($source) : null;
        $declarations = new NodeFinder()->findInstanceOf(new NodeTraverser(new NameResolver())->traverse($nodes ?? []), ClassLike::class);
        $named = array_filter($declarations, static fn (ClassLike $node): bool => $node->namespacedName?->toString() === $class->getName());
        // PHPStan gives an anonymous class a name of its own that the source lacks, so it is found by the line it starts on; two on one line keep the reflection's answer.
        $found = [] !== $named ? $named : array_filter($declarations, static fn (ClassLike $node): bool => $node instanceof Class_ && !$node->name instanceof Identifier && $node->getStartLine() === $class->getStartLine());

        return 1 === count($found) ? reset($found) : null;
    }

    private static function visibilityIn(?int $modifiers): ?int
    {
        $visibility = ($modifiers ?? 0) & Modifiers::VISIBILITY_MASK;

        return 0 === $visibility ? null : $visibility;
    }

    // An alias without a trait's name is about any trait, because PHP looks for the method in every trait of the class; insteadof is about each trait it leaves out.
    /**
     * @param array<TraitUseAdaptation> $adaptations
     *
     * @return array<TraitUseAdaptation>
     */
    private static function about(array $adaptations, string $trait, string $method): array
    {
        return array_filter($adaptations, static function (TraitUseAdaptation $adaptation) use ($trait, $method): bool {
            $named = $adaptation instanceof Precedence ? $adaptation->insteadof : array_filter([$adaptation->trait]);

            return $adaptation->method->toLowerString() === $method && (([] === $named) || array_any($named, static fn (Name $name): bool => $name->toLowerString() === $trait));
        });
    }

    /**
     * @param array<TraitUseAdaptation> $about
     *
     * @return array<string, int>
     */
    private static function namesOf(string $method, int $visibility, array $about): array
    {
        $names = [$method => $visibility];
        foreach ($about as $adaptation) {
            if ($adaptation instanceof Alias) {
                $names[$adaptation->newName?->toLowerString() ?? $method] = (self::visibilityIn($adaptation->newModifier) ?? $visibility) | ($visibility & Modifiers::ABSTRACT);
            }
        }

        return array_any($about, static fn (TraitUseAdaptation $adaptation): bool => $adaptation instanceof Precedence) ? array_diff_key($names, [$method => true]) : $names;
    }

    private static function composed(?int $first, int $next): int
    {
        return null === $first || (0 !== ($first & Modifiers::ABSTRACT) && 0 === ($next & Modifiers::ABSTRACT)) ? $next : $first;
    }
}
