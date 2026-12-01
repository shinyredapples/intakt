<?php

declare(strict_types=1);

namespace Intakt\Gates\PhpStan;

use PhpParser\Modifiers;

// the methods one class takes from its traits are composed the way PHP composes them, each wrapper trait first and then the class, because a name must be followed along its route: the declaration it ends at cannot tell which wrapper supplied it
/**
 * @phpstan-import-type UseBlock from TraitAliasCollector
 * @phpstan-import-type UsedTrait from TraitAliasCollector
 * @phpstan-import-type AliasRecord from TraitAliasCollector
 * @phpstan-import-type Exclusion from TraitAliasCollector
 *
 * @phpstan-type Uses array{declarer: array{string, string}, own: array<string, int>, traits: list<UsedTrait>, aliases: list<AliasRecord>, rules: TraitCompositionRules}
 * @phpstan-type Statements array{declarer: array{string, string}, own: list<string>, traits: list<UsedTrait>, aliases: array<string, list<AliasRecord>>, exclusions: array<string, list<Exclusion>>}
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

        $this->uses = array_map($this->indexed(...), $uses);
    }

    /**
     * @return array<string, ComposedTraitMethod>
     */
    public function methodsOf(string $declarer): array
    {
        return $this->takenBy($declarer, []);
    }

    // because a trait may declare many methods, TraitCompositionRules indexes the names a method is looked up by once for all of them
    /**
     * @param Statements $uses
     *
     * @return Uses
     */
    private function indexed(array $uses): array
    {
        $aliases = array_merge([], ...array_values($uses['aliases']));
        $rules = new TraitCompositionRules($uses['own'], $aliases, array_merge([], ...array_values($uses['exclusions'])));

        return ['declarer' => $uses['declarer'], 'own' => array_flip($uses['own']), 'traits' => $uses['traits'], 'aliases' => $aliases, 'rules' => $rules];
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
        $brought = [];

        foreach ($uses['traits'] as $trait) {
            $methods = array_values($this->methodsIn($trait, [...$path, $key]));
            $copies = array_merge([], ...array_map(fn (ComposedTraitMethod $method): array => $this->copiesOf($method, $trait['name'], $uses), $methods));
            $taken = $this->bound($taken, $copies, $uses['rules']);
            $brought += $this->broughtNames($methods, $trait['name']);
        }

        return $taken + $this->unresolved($brought, $uses);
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
            $taken[strtolower($method['fact']['name'])] = new ComposedTraitMethod($method['fact'], $method['source'], $method['named'], $method['aliased']);
        }

        return $taken;
    }

    // because PHP copies a method under each alias even when insteadof excludes its own name, and only a method that is not excluded keeps that name, with the visibility TraitCompositionRules gives it
    /**
     * @param Uses $uses
     *
     * @return list<ComposedTraitMethod>
     */
    private function copiesOf(ComposedTraitMethod $method, string $trait, array $uses): array
    {
        $adapted = $uses['rules']->adapted($method->name(), $trait, $method->modifiers());
        $copies = [];
        $kept = 0 === $adapted['visibility'] ? $method : $method->withVisibility($adapted['visibility']);

        foreach ($adapted['aliases'] as $alias) {
            $place = [$uses['declarer'][0], $alias['line'], $uses['declarer'][1]];
            $copies[] = $method->underAlias((string) $alias['name'], $alias['visibility'], $place);
            $kept = $kept->aliasedAt($place);
        }

        return $adapted['excluded'] ? $copies : [...$copies, $kept];
    }

    // because TraitCompositionRules decides which of the methods that share a name the class or trait keeps
    /**
     * @param array<string, ComposedTraitMethod> $taken
     * @param list<ComposedTraitMethod>          $copies
     *
     * @return array<string, ComposedTraitMethod>
     */
    private function bound(array $taken, array $copies, TraitCompositionRules $rules): array
    {
        foreach ($copies as $copy) {
            $name = strtolower($copy->name());
            $kept = $taken[$name] ?? null;

            if ($rules->replaces($name, $kept?->modifiers(), $copy->modifiers())) {
                $taken[$name] = $copy;
            }
        }

        return $taken;
    }

    // because an adaptation names a method alone or with its trait, each method is found under both
    /**
     * @param list<ComposedTraitMethod> $methods
     *
     * @return array<string, int>
     */
    private function broughtNames(array $methods, string $trait): array
    {
        $names = array_map(static fn (ComposedTraitMethod $method): string => strtolower($method->name()), $methods);

        return array_flip([...$names, ...array_map(static fn (string $name): string => strtolower($trait).'::'.$name, $names)]);
    }

    // because PHP refuses an alias of a method no used trait brings, one that finds none here names a method of a trait declaration the gate could not read, so the alias is judged instead of skipped
    /**
     * @param array<string, int> $brought
     * @param Uses               $uses
     *
     * @return array<string, ComposedTraitMethod>
     */
    private function unresolved(array $brought, array $uses): array
    {
        $unresolved = [];

        foreach ($uses['aliases'] as $alias) {
            $name = $alias['name'];

            if (null !== $name && !isset($uses['own'][strtolower($name)]) && !$this->isBrought($alias, $brought)) {
                $place = [$uses['declarer'][0], $alias['line'], $uses['declarer'][1]];
                $fact = ['name' => $name, 'line' => $alias['line'], 'visibility' => 0 === $alias['visibility'] ? Modifiers::PUBLIC : $alias['visibility'], 'abstract' => false, 'marked' => false, 'provider' => false];
                $unresolved[strtolower($name)] = new ComposedTraitMethod($fact, $place, $place);
            }
        }

        return $unresolved;
    }

    /**
     * @param AliasRecord        $alias
     * @param array<string, int> $brought
     */
    private function isBrought(array $alias, array $brought): bool
    {
        return isset($brought[strtolower(null === $alias['trait'] ? $alias['method'] : $alias['trait'].'::'.$alias['method'])]);
    }
}
