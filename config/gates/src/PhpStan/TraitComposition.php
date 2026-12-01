<?php

declare(strict_types=1);

namespace Intakt\Gates\PhpStan;

// the methods one class takes from its traits are composed the way PHP composes them, each wrapper trait first and then the class, because a name must be followed along its route: the declaration it ends at cannot tell which wrapper supplied it
/**
 * @phpstan-import-type UseBlock from TraitAliasCollector
 * @phpstan-import-type UsedTrait from TraitAliasCollector
 * @phpstan-import-type AliasRecord from TraitAliasCollector
 * @phpstan-import-type Exclusion from TraitAliasCollector
 *
 * @phpstan-type Uses array{declarer: array{string, string}, own: list<string>, traits: list<UsedTrait>, aliases: array<string, list<AliasRecord>>, exclusions: array<string, list<Exclusion>>}
 */
final readonly class TraitComposition
{
    /**
     * @var array<string, Uses>
     */
    private array $uses;

    // keyed by statement because PHPStan visits the block of a wrapper once for every route that leads to it, while PHP applies each statement once
    /**
     * @param list<UseBlock> $blocks
     */
    public function __construct(array $blocks)
    {
        $uses = [];

        foreach ($blocks as $block) {
            $declarer = strtolower($block['declarer'][1]);
            $uses[$declarer] ??= ['declarer' => $block['declarer'], 'own' => $block['own'], 'traits' => $block['traits'], 'aliases' => [], 'exclusions' => []];
            $uses[$declarer]['aliases'][$block['statement']] = $block['aliases'];
            $uses[$declarer]['exclusions'][$block['statement']] = $block['exclusions'];
        }

        $this->uses = $uses;
    }

    /**
     * @return array<string, ComposedTraitMethod>
     */
    public function methodsOf(string $declarer): array
    {
        return $this->takenBy($declarer, []);
    }

    // the path is kept because traits that use each other in a cycle, a fatal error only at run time, must not send the gate into an endless recursion
    /**
     * @param list<string> $path
     *
     * @return array<string, ComposedTraitMethod>
     */
    private function takenBy(string $declarer, array $path): array
    {
        $key = strtolower($declarer);
        $uses = $this->uses[$key] ?? null;

        if (null === $uses || in_array($key, $path, true)) {
            return [];
        }

        $taken = [];
        $rules = new TraitCompositionRules($uses['own'], array_merge([], ...array_values($uses['aliases'])), array_merge([], ...array_values($uses['exclusions'])));

        foreach ($uses['traits'] as $trait) {
            $methods = array_values($this->methodsIn($trait, [...$path, $key]));
            $copies = array_merge([], ...array_map(static fn (ComposedTraitMethod $method): array => self::copiesOf($method, $rules->adapted($method->name(), $trait['name']), $uses['declarer']), $methods));
            $taken = array_reduce($copies, static fn (array $bound, ComposedTraitMethod $copy): array => self::bound($bound, $copy, $rules), $taken);
        }

        return $taken;
    }

    // because a method the trait declares itself wins over one it takes from another trait
    /**
     * @param UsedTrait    $trait
     * @param list<string> $path
     *
     * @return array<string, ComposedTraitMethod>
     */
    private function methodsIn(array $trait, array $path): array
    {
        $declared = [];

        foreach ($trait['methods'] as $fact) {
            $declared[strtolower($fact['name'])] = new ComposedTraitMethod($fact, [$trait['file'], $fact['line'], $trait['name']]);
        }

        return $declared + (isset($this->uses[strtolower($trait['name'])]) ? $this->takenBy($trait['name'], $path) : $this->takenAsExposed($trait));
    }

    // because a wrapper trait whose `use` block a changed-files run did not analyze has no collected block, its taken methods come as the wrapper exposes them, so their names are not lost
    /**
     * @param UsedTrait $trait
     *
     * @return array<string, ComposedTraitMethod>
     */
    private function takenAsExposed(array $trait): array
    {
        $taken = [];

        foreach ($trait['taken'] as $method) {
            $taken[strtolower($method['fact']['name'])] = new ComposedTraitMethod($method['fact'], $method['source']);
        }

        return $taken;
    }

    // because PHP copies a method under each alias even when insteadof excludes its own name, and only a method that is not excluded keeps that name, with the visibility TraitCompositionRules gives it
    /**
     * @param array{aliases: list<AliasRecord>, visibility: int, excluded: bool} $adapted
     * @param array{string, string}                                              $declarer
     *
     * @return list<ComposedTraitMethod>
     */
    private static function copiesOf(ComposedTraitMethod $method, array $adapted, array $declarer): array
    {
        $copies = [];
        $kept = 0 === $adapted['visibility'] ? $method : $method->withVisibility($adapted['visibility']);

        foreach ($adapted['aliases'] as $alias) {
            $place = [$declarer[0], $alias['line'], $declarer[1]];
            $copies[] = $method->underAlias((string) $alias['name'], $alias['visibility'], $place);
            $kept = $kept->aliasedAt($place);
        }

        return $adapted['excluded'] ? $copies : [...$copies, $kept];
    }

    // because TraitCompositionRules decides which of the methods that share a name the class or trait keeps
    /**
     * @param array<string, ComposedTraitMethod> $taken
     *
     * @return array<string, ComposedTraitMethod>
     */
    private static function bound(array $taken, ComposedTraitMethod $copy, TraitCompositionRules $rules): array
    {
        $name = strtolower($copy->name());

        return $rules->replaces($name, isset($taken[$name]) ? $taken[$name]->modifiers() : null, $copy->modifiers()) ? array_replace($taken, [$name => $copy]) : $taken;
    }
}
