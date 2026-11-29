<?php

declare(strict_types=1);

namespace Intakt\Gates\PhpStan;

use PhpParser\Modifiers;
use PhpParser\Node;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\Trait_;
use PhpParser\Node\Stmt\TraitUse;
use PhpParser\Node\Stmt\TraitUseAdaptation\Alias;
use PhpParser\Node\Stmt\TraitUseAdaptation\Precedence;
use PhpParser\NodeFinder;
use PHPStan\Analyser\Scope;
use PHPStan\BetterReflection\Reflection\Adapter\ReflectionMethod;
use PHPStan\Collectors\Collector;
use PHPStan\Parser\Parser;
use PHPStan\Reflection\ClassReflection;

/**
 * @phpstan-type Place array{string, int, string}
 * @phpstan-type MethodFact array{name: string, line: int, visibility: int, abstract: bool, marked: bool, provider: bool}
 * @phpstan-type TakenMethod array{fact: MethodFact, source: Place, named: Place|null}
 * @phpstan-type UsedTrait array{name: string, file: string, methods: list<MethodFact>, taken: list<TakenMethod>}
 * @phpstan-type AliasRecord array{trait: string|null, method: string, name: string|null, visibility: int, line: int}
 * @phpstan-type Exclusion array{trait: string, method: string}
 * @phpstan-type Adaptations array{aliases: list<AliasRecord>, exclusions: list<Exclusion>}
 * @phpstan-type UseBlock array{class: Place, declarer: array{string, string}, statement: string, own: list<string>, traits: list<UsedTrait>, aliases: list<AliasRecord>, exclusions: list<Exclusion>}
 *
 * @implements Collector<TraitUse, UseBlock>
 */
final readonly class TraitAliasCollector implements Collector
{
    private SentenceTestName $names;

    public function __construct(private Parser $parser)
    {
        $this->names = new SentenceTestName();
    }

    public function getNodeType(): string
    {
        return TraitUse::class;
    }

    // PHPStan visits a trait's own `use` once inside each class that uses the trait, so the blocks of a class and of every wrapper trait on the way to a method are recorded per class, and TraitComposition follows the route each name takes through them
    /**
     * @return UseBlock|null
     */
    public function processNode(Node $node, Scope $scope): ?array
    {
        $class = $scope->getClassReflection();

        if (!$class instanceof ClassReflection || !PhpUnitTestMethod::isTestCase($class)) {
            return null;
        }

        $declarer = $scope->getTraitReflection() ?? $class;

        return [
            'class' => [(string) $class->getFileName(), $class->getNativeReflection()->getStartLine(), $class->getName()],
            'declarer' => [(string) $declarer->getFileName(), $declarer->getName()],
            // with the file position, because two `use` statements on one line are two statements PHP applies one after the other
            'statement' => $node->getStartFilePos().':'.$node->getStartLine().':'.implode(',', array_map(static fn (Name $trait): string => $trait->toString(), $node->traits)),
            'own' => array_map(static fn (ReflectionMethod $method): string => strtolower($method->getName()), $this->ownMethods($declarer)),
            'traits' => array_map($this->usedTrait(...), array_values($declarer->getTraits())),
            'aliases' => $this->aliases($node),
            'exclusions' => $this->exclusions($node),
        ];
    }

    // because a method a class or trait takes from a trait still names that trait as its declaring class, while one it declares itself names the class or trait
    /**
     * @return list<ReflectionMethod>
     */
    private function ownMethods(ClassReflection $owner): array
    {
        return array_values(array_filter(
            $owner->getNativeReflection()->getMethods(),
            static fn (ReflectionMethod $method): bool => 0 === strcasecmp($method->getBetterReflection()->getDeclaringClass()->getName(), $owner->getName()),
        ));
    }

    /**
     * @return UsedTrait
     */
    private function usedTrait(ClassReflection $trait): array
    {
        $own = $this->ownMethods($trait);
        $taken = array_values(array_udiff($trait->getNativeReflection()->getMethods(), $own, static fn (ReflectionMethod $left, ReflectionMethod $right): int => strcasecmp($left->getName(), $right->getName())));
        $adaptations = [] === $taken ? ['aliases' => [], 'exclusions' => []] : $this->adaptationsIn($trait);

        return [
            'name' => $trait->getName(),
            'file' => (string) $trait->getFileName(),
            'methods' => array_map(fn (ReflectionMethod $method): array => $this->fact($trait, $method), $own),
            'taken' => array_map(fn (ReflectionMethod $method): array => $this->takenFact($trait, $method, $adaptations), $taken),
        ];
    }

    // because a wrapper trait whose file a changed-files run did not analyze has no collected block, its own `use` blocks are read from its file as written; the declaration is matched by its name too, since several traits may start on one line
    /**
     * @return Adaptations
     */
    private function adaptationsIn(ClassReflection $trait): array
    {
        $file = $trait->getFileName();
        $line = $trait->getNativeReflection()->getStartLine();
        $declaration = null === $file ? null : new NodeFinder()->findFirst(
            $this->parser->parseFile($file),
            static fn (Node $node): bool => $node instanceof Trait_ && $node->getStartLine() === $line && $node->namespacedName instanceof Name && self::names($node->namespacedName->toString(), $trait),
        );
        $uses = $declaration instanceof Trait_ ? $declaration->getTraitUses() : [];

        return [
            'aliases' => array_merge([], ...array_map($this->aliases(...), $uses)),
            'exclusions' => array_merge([], ...array_map($this->exclusions(...), $uses)),
        ];
    }

    /**
     * @return MethodFact
     */
    private function fact(ClassReflection $trait, ReflectionMethod $method): array
    {
        return [
            'name' => $method->getName(),
            'line' => (int) $method->getStartLine(),
            'visibility' => $method->isPublic() ? Modifiers::PUBLIC : Modifiers::PRIVATE,
            'abstract' => $method->isAbstract(),
            'marked' => PhpUnitTestMethod::isMarked($method),
            'provider' => $this->names->mayBeProvider($trait, $method),
        ];
    }

    // because a changed-files run may leave out a wrapper trait's own `use` block, the methods the wrapper takes from its traits are kept as the wrapper exposes them, so the composition still reaches them
    /**
     * @param Adaptations $adaptations
     *
     * @return TakenMethod
     */
    private function takenFact(ClassReflection $trait, ReflectionMethod $method, array $adaptations): array
    {
        $declarer = $method->getBetterReflection()->getDeclaringClass();
        $supplied = $this->supplier($trait, $method->getName(), $adaptations);

        return [
            'fact' => ['visibility' => $this->visibilityOf($method, $supplied, $adaptations)] + $this->fact($trait, $method),
            'source' => [(string) $declarer->getFileName(), (int) $method->getStartLine(), $declarer->getName()],
            'named' => $this->namedAt($trait, $method->getName(), $supplied),
        ];
    }

    // because PHP takes the method from the trait the alias names (also when an insteadof excludes that trait's own name), or else from the first trait that brings the name and that no insteadof excludes, so a protected method insteadof sets aside does not hide the public one it selects, and binds a concrete method in place of an abstract one another trait brings first; because every alias that gives the name and every trait that brings it directly compete for that slot, a direct method is a candidate beside the aliases, in the order of the traits that bring them
    /**
     * @param Adaptations $adaptations
     *
     * @return array{AliasRecord|null, ClassReflection|null}
     */
    private function supplier(ClassReflection $wrapper, string $name, array $adaptations): array
    {
        $aliases = array_values(array_filter($adaptations['aliases'], static fn (array $adaptation): bool => null !== $adaptation['name'] && 0 === strcasecmp($adaptation['name'], $name)));
        $position = array_flip(array_map(static fn (ClassReflection $trait): string => $trait->getName(), array_values($wrapper->getTraits())));
        $candidates = [];

        foreach ([...$aliases, null] as $alias) {
            $original = $alias['method'] ?? $name;

            foreach ($this->traitsBringing($wrapper, ['trait' => $alias['trait'] ?? null, 'method' => $original], $adaptations['exclusions']) as $trait) {
                $candidates[] = [$alias, $trait, $original];
            }
        }

        usort($candidates, static fn (array $left, array $right): int => $position[$left[1]->getName()] <=> $position[$right[1]->getName()]);
        $bound = array_find($candidates, static fn (array $candidate): bool => !$candidate[1]->getNativeReflection()->getMethod($candidate[2])->isAbstract()) ?? $candidates[0] ?? null;

        return null === $bound ? [$aliases[0] ?? null, null] : [$bound[0], $bound[1]];
    }

    /**
     * @param array{trait: string|null, method: string} $adaptation
     * @param list<Exclusion>                           $exclusions
     *
     * @return list<ClassReflection>
     */
    private function traitsBringing(ClassReflection $wrapper, array $adaptation, array $exclusions): array
    {
        $named = $adaptation['trait'];
        $traits = null === $named
            ? $this->unexcludedTraits($wrapper, $adaptation['method'], $exclusions)
            : array_filter($wrapper->getTraits(), static fn (ClassReflection $trait): bool => self::names($named, $trait));

        return array_values(array_filter($traits, static fn (ClassReflection $trait): bool => $trait->getNativeReflection()->hasMethod($adaptation['method'])));
    }

    /**
     * @param array{AliasRecord|null, ClassReflection|null} $supplied
     * @param Adaptations                                   $adaptations
     */
    private function visibilityOf(ReflectionMethod $method, array $supplied, array $adaptations): int
    {
        $name = $method->getName();
        [$alias, $source] = $supplied;
        $written = null === $alias ? $this->hiddenTo($adaptations, $name, $source) : $alias['visibility'];

        if (0 !== $written) {
            return $written;
        }

        if (!$source instanceof ClassReflection) {
            return $method->isPublic() ? Modifiers::PUBLIC : Modifiers::PRIVATE;
        }

        return $this->visibilityIn($source, $alias['method'] ?? $name);
    }

    // because PHP lets the last visibility-only adaptation win and applies one that names a trait to that trait's method only, so a change of the trait insteadof excludes does not hide the method it selects
    /**
     * @param Adaptations $adaptations
     */
    private function hiddenTo(array $adaptations, string $name, ?ClassReflection $source): int
    {
        $hiding = array_find(
            array_reverse($adaptations['aliases']),
            static fn (array $adaptation): bool => null === $adaptation['name'] && 0 !== $adaptation['visibility'] && 0 === strcasecmp($adaptation['method'], $name)
                && (null === $adaptation['trait'] || $source instanceof ClassReflection && self::names($adaptation['trait'], $source)),
        );

        return $hiding['visibility'] ?? 0;
    }

    // because the supplying trait may itself be a wrapper that is not analyzed, whose reflection has the same flaw, a method it takes from its own traits is resolved through its `use` blocks as well
    private function visibilityIn(ClassReflection $trait, string $name): int
    {
        $method = $trait->getNativeReflection()->getMethod($name);

        if (0 !== strcasecmp($method->getBetterReflection()->getDeclaringClass()->getName(), $trait->getName())) {
            return $this->exposedVisibility($trait, $method, $this->adaptationsIn($trait));
        }

        return $method->isPublic() ? Modifiers::PUBLIC : Modifiers::PRIVATE;
    }

    // because BetterReflection gives a method that one block both aliases and hides the wrong visibility (upstream/phpstan-trait-alias-drops-visibility/): an alias takes its own modifier or the trait method's visibility, and an original name the last visibility-only adaptation that applies to the trait supplying it, since PHP applies a change that names the trait insteadof excludes to that trait's method only
    /**
     * @param Adaptations $adaptations
     */
    private function exposedVisibility(ClassReflection $wrapper, ReflectionMethod $method, array $adaptations): int
    {
        return $this->visibilityOf($method, $this->supplier($wrapper, $method->getName(), $adaptations), $adaptations);
    }

    // because the name a method has in the wrapper is given by the alias that wins its slot, the method is reported at that alias as the wrapper exposes it, the place the composition gives an analyzed wrapper's alias; a method the supplying trait itself takes from a wrapper that is not analyzed is followed into that trait's `use` blocks
    /**
     * @param array{AliasRecord|null, ClassReflection|null} $supplied
     *
     * @return Place|null
     */
    private function namedAt(ClassReflection $wrapper, string $name, array $supplied): ?array
    {
        [$alias, $source] = $supplied;

        if (null !== $alias) {
            return [(string) $wrapper->getFileName(), $alias['line'], $wrapper->getName()];
        }

        if (!$source instanceof ClassReflection || 0 === strcasecmp($source->getNativeReflection()->getMethod($name)->getBetterReflection()->getDeclaringClass()->getName(), $source->getName())) {
            return null;
        }

        return $this->namedAt($source, $name, $this->supplier($source, $name, $this->adaptationsIn($source)));
    }

    /**
     * @param list<Exclusion> $exclusions
     *
     * @return list<ClassReflection>
     */
    private function unexcludedTraits(ClassReflection $wrapper, string $original, array $exclusions): array
    {
        return array_values(array_filter($wrapper->getTraits(), static fn (ClassReflection $trait): bool => !array_any($exclusions, static fn (array $exclusion): bool => self::names($exclusion['trait'], $trait) && 0 === strcasecmp($exclusion['method'], $original))));
    }

    private static function names(string $written, ClassReflection $trait): bool
    {
        return 0 === strcasecmp(ltrim($written, '\\'), $trait->getName());
    }

    // because BetterReflection gives a method that one block both aliases and changes the visibility of the wrong visibility (upstream/phpstan-trait-alias-drops-visibility/), the adaptations are recorded as the block writes them
    /**
     * @return list<AliasRecord>
     */
    private function aliases(TraitUse $use): array
    {
        $aliases = [];

        foreach ($use->adaptations as $adaptation) {
            if ($adaptation instanceof Alias) {
                $aliases[] = [
                    'trait' => $adaptation->trait?->toString(),
                    'method' => $adaptation->method->toString(),
                    'name' => $adaptation->newName?->toString(),
                    'visibility' => (int) $adaptation->newModifier & Modifiers::VISIBILITY_MASK,
                    'line' => $adaptation->getStartLine(),
                ];
            }
        }

        return $aliases;
    }

    /**
     * @return list<Exclusion>
     */
    private function exclusions(TraitUse $use): array
    {
        $exclusions = [];

        foreach ($use->adaptations as $adaptation) {
            if ($adaptation instanceof Precedence) {
                $exclusions = [...$exclusions, ...array_map(static fn (Name $excluded): array => ['trait' => $excluded->toString(), 'method' => $adaptation->method->toString()], array_values($adaptation->insteadof))];
            }
        }

        return $exclusions;
    }
}
