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
 * @phpstan-type TakenMethod array{fact: MethodFact, source: Place, named: Place|null, aliased: list<Place>}
 * @phpstan-type UsedTrait array{name: string, file: string, methods: list<MethodFact>, taken: list<TakenMethod>}
 * @phpstan-type AliasRecord array{trait: string|null, method: string, name: string|null, visibility: int, line: int}
 * @phpstan-type Exclusion array{trait: string, method: string}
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
        $traits = $this->traitsBelow($declarer, [], [$declarer->getName()]);

        return ['class' => $this->place($class), ...$this->block($node, $declarer, $traits)];
    }

    // because several `use` statements and several wrappers lead to the same trait, each trait below the class or trait is read once, the traits it uses before it, so the work grows with the number of traits and not with the routes to them; the path ends a cycle of traits that use each other
    /**
     * @param array<string, UsedTrait> $known
     * @param non-empty-list<string>   $path
     *
     * @return array<string, UsedTrait>
     */
    private function traitsBelow(ClassReflection $declarer, array $known, array $path): array
    {
        foreach ($declarer->getTraits() as $trait) {
            $name = $trait->getName();

            if (!isset($known[$name]) && !in_array($name, $path, true)) {
                $known = $this->traitsBelow($trait, $known, [...$path, $name]);
                $known[$name] = $this->usedTrait($trait, $known);
            }
        }

        return $known;
    }

    /**
     * @return Place
     */
    private function place(ClassReflection $class): array
    {
        return [(string) $class->getFileName(), $class->getNativeReflection()->getStartLine(), $class->getName()];
    }

    /**
     * @param array<string, UsedTrait> $known
     *
     * @return array{declarer: array{string, string}, statement: string, own: list<string>, traits: list<UsedTrait>, aliases: list<AliasRecord>, exclusions: list<Exclusion>}
     */
    private function block(TraitUse $node, ClassReflection $declarer, array $known): array
    {
        return [
            'declarer' => [(string) $declarer->getFileName(), $declarer->getName()],
            // with the file position, because two `use` statements on one line are two statements PHP applies one after the other
            'statement' => $node->getStartFilePos().':'.$node->getStartLine().':'.implode(',', array_map(static fn (Name $trait): string => $trait->toString(), $node->traits)),
            'own' => $this->ownNames($declarer),
            'traits' => array_values(array_filter(array_map(static fn (ClassReflection $trait): ?array => $known[$trait->getName()] ?? null, $declarer->getTraits()))),
            'aliases' => $this->aliases($node),
            'exclusions' => $this->exclusions($node),
        ];
    }

    /**
     * @return list<string>
     */
    private function ownNames(ClassReflection $owner): array
    {
        return array_map(static fn (ReflectionMethod $method): string => strtolower($method->getName()), $this->ownMethods($owner));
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
     * @param array<string, UsedTrait> $known
     *
     * @return UsedTrait
     */
    private function usedTrait(ClassReflection $trait, array $known): array
    {
        $methods = $this->ownMethods($trait);
        // because only the place of a test method whose name is no sentence is ever reported, a trait that takes no method and declares no such one is not parsed
        $isParsed = [] !== $trait->getTraits() || array_any($methods, fn (ReflectionMethod $method): bool => PhpUnitTestMethod::isNamedOrMarked($method) && !$this->names->isSentence($method->getName()));
        $declarations = $isParsed ? $this->declarationsOf($trait) : [];
        $lines = $this->nameLines($declarations);

        return [
            'name' => $trait->getName(),
            'file' => (string) $trait->getFileName(),
            'methods' => array_map(fn (ReflectionMethod $method): array => $this->fact($trait, $method, $lines[$method->getStartLine().':'.$method->getName()] ?? (int) $method->getStartLine()), $methods),
            'taken' => [] === $trait->getTraits() ? [] : $this->takenBy($trait, $declarations, $known),
        ];
    }

    // because several traits may start on one line, the declaration is matched by its name too, and every declaration of that name on that line is read, as PHPStan reads them for an analyzed wrapper, so a wrapper declared in both branches of a condition is composed from both (intakt.traitDeclaredOnce refuses such a file on a full run)
    /**
     * @return list<Trait_>
     */
    private function declarationsOf(ClassReflection $trait): array
    {
        $file = $trait->getFileName();
        $line = $trait->getNativeReflection()->getStartLine();
        $declared = null === $file ? [] : new NodeFinder()->findInstanceOf($this->parser->parseFile($file), Trait_::class);

        return array_values(array_filter(
            $declared,
            static fn (Trait_ $declaration): bool => $declaration->getStartLine() === $line && 0 === strcasecmp((string) $declaration->namespacedName?->toString(), $trait->getName()),
        ));
    }

    // because reflection knows only where a declaration starts, at its attributes or modifiers, while an analyzed run reports the line of the name; one index per trait, so the method list is read once and not for each method
    /**
     * @param list<Trait_> $declarations
     *
     * @return array<string, int>
     */
    private function nameLines(array $declarations): array
    {
        $lines = [];

        foreach (array_merge([], ...array_map(static fn (Trait_ $declaration): array => $declaration->getMethods(), $declarations)) as $method) {
            $lines[$method->getStartLine().':'.$method->name->toString()] ??= $method->name->getStartLine();
        }

        return $lines;
    }

    /**
     * @return MethodFact
     */
    private function fact(ClassReflection $trait, ReflectionMethod $method, int $line): array
    {
        return [
            'name' => $method->getName(),
            'line' => $line,
            'visibility' => $method->isPublic() ? Modifiers::PUBLIC : Modifiers::PRIVATE,
            'abstract' => $method->isAbstract(),
            'marked' => PhpUnitTestMethod::isMarked($method),
            'provider' => $this->names->mayBeProvider($trait, $method),
        ];
    }

    // because a changed-files run may leave out a wrapper trait's file, and so collect no block of it, the wrapper's `use` blocks are read from its file as written and composed as an analyzed wrapper's are, so both runs judge the same names at the same places
    /**
     * @param list<Trait_>             $declarations
     * @param array<string, UsedTrait> $known
     *
     * @return list<TakenMethod>
     */
    private function takenBy(ClassReflection $wrapper, array $declarations, array $known): array
    {
        $blocks = array_map(fn (TraitUse $use): array => ['class' => $this->place($wrapper), ...$this->block($use, $wrapper, $known)], $this->usesIn($declarations));
        $composed = new TraitComposition($blocks)->methodsOf($wrapper->getName());
        $methods = $composed + $this->reflected($wrapper, $known, $composed);

        // because only one of two declarations on one line is loaded, and the other one may hide a method, each method of such a wrapper is judged as public
        if (count($declarations) > 1) {
            $methods = array_map(static fn (ComposedTraitMethod $method): ComposedTraitMethod => $method->withVisibility(Modifiers::PUBLIC), $methods);
        }

        return array_map(
            static fn (ComposedTraitMethod $method): array => ['fact' => $method->fact, 'source' => $method->source, 'named' => $method->namedAt, 'aliased' => $method->aliasedAt],
            array_values($methods),
        );
    }

    // because the names a wrapper's traits bring must not be lost, a declaration that is not found counts as a block without adaptations
    /**
     * @param list<Trait_> $declarations
     *
     * @return non-empty-list<TraitUse>
     */
    private function usesIn(array $declarations): array
    {
        $uses = array_merge([], ...array_map(static fn (Trait_ $declaration): array => $declaration->getTraitUses(), $declarations));

        return [] === $uses ? [new TraitUse([])] : $uses;
    }

    // because a name PHP gives the wrapper must not be lost when its declaration is not found as written, the methods reflection shows are kept beside the composed ones
    /**
     * @param array<string, UsedTrait>           $known
     * @param array<string, ComposedTraitMethod> $composed
     *
     * @return array<string, ComposedTraitMethod>
     */
    private function reflected(ClassReflection $wrapper, array $known, array $composed): array
    {
        $present = $composed + array_flip($this->ownNames($wrapper));
        $lines = [];
        $methods = [];

        foreach ($wrapper->getNativeReflection()->getMethods() as $method) {
            $name = strtolower($method->getName());
            $declarer = $method->getBetterReflection()->getDeclaringClass();

            if (!isset($present[$name])) {
                $lines[$declarer->getName()] ??= array_change_key_case(array_column($known[$declarer->getName()]['methods'] ?? [], 'line', 'name'));
                $line = $lines[$declarer->getName()][$name] ?? (int) $method->getStartLine();
                $methods[$name] = new ComposedTraitMethod($this->fact($wrapper, $method, $line), [(string) $declarer->getFileName(), $line, $declarer->getName()]);
            }
        }

        return $methods;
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
                $exclusions[] = array_map(static fn (Name $excluded): array => ['trait' => $excluded->toString(), 'method' => $adaptation->method->toString()], array_values($adaptation->insteadof));
            }
        }

        return array_merge([], ...$exclusions);
    }
}
