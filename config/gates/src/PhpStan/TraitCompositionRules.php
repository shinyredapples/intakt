<?php

declare(strict_types=1);

namespace Intakt\Gates\PhpStan;

use PhpParser\Modifiers;

// PHP's rules for composing the methods one class or trait takes from its traits, on plain values, so every gate that follows a trait method gives the same answer: TraitMethodVisibility reads the values from source, TraitComposition from collector data.
/**
 * @phpstan-import-type AliasRecord from TraitAliasCollector
 * @phpstan-import-type Exclusion from TraitAliasCollector
 */
final readonly class TraitCompositionRules
{
    /**
     * @var array<string, int>
     */
    private array $own;

    /**
     * @var array<string, non-empty-list<AliasRecord>>
     */
    private array $aliasesOf;

    /**
     * @var array<string, int>
     */
    private array $excluded;

    // own holds lower-case names, because PHP compares method names without regard to case; each list is indexed once, so the work grows with the methods and not with their square.
    /**
     * @param list<string>      $own
     * @param list<AliasRecord> $aliases
     * @param list<Exclusion>   $exclusions
     */
    public function __construct(array $own, array $aliases, array $exclusions)
    {
        $aliasesOf = [];
        foreach ($aliases as $alias) {
            $aliasesOf[strtolower($alias['method'])][] = $alias;
        }

        $this->own = array_flip($own);
        $this->aliasesOf = $aliasesOf;
        $this->excluded = array_flip(array_map(static fn (array $exclusion): string => strtolower($exclusion['trait'].'::'.$exclusion['method']), $exclusions));
    }

    // An alias without a trait's name is about every trait, because PHP looks for the method in each trait of the class; insteadof is about each trait it leaves out. A modifier alias without a new name sets the original's modifiers, the last one wins, and one without a visibility gives back the trait's own (PHP 8.5's reflection: `read as public; read as final;` on a protected method ends protected), so its visibility 0 means the trait's. An abstract method keeps its name whatever insteadof says, because PHP 8.5 applies the exclusions before it binds the abstract methods.
    /**
     * @return array{aliases: list<AliasRecord>, visibility: int, excluded: bool}
     */
    public function adapted(string $method, string $trait, int $declared): array
    {
        $about = array_values(array_filter(
            $this->aliasesOf[strtolower($method)] ?? [],
            static fn (array $alias): bool => null === $alias['trait'] || 0 === strcasecmp($alias['trait'], $trait),
        ));
        $modifiers = array_values(array_filter($about, static fn (array $alias): bool => null === $alias['name']));

        return [
            'aliases' => array_values(array_filter($about, static fn (array $alias): bool => null !== $alias['name'])),
            'visibility' => [] === $modifiers ? 0 : $modifiers[count($modifiers) - 1]['visibility'],
            'excluded' => 0 === ($declared & Modifiers::ABSTRACT) && isset($this->excluded[strtolower($trait.'::'.$method)]),
        ];
    }

    // A method the class or trait declares itself wins over a trait's; among traits a concrete method replaces an abstract one of its name, whatever the visibilities, and otherwise the first one stays. The modifiers are PHP-Parser's, of which only the abstract one counts here.
    public function replaces(string $name, ?int $firstModifiers, int $nextModifiers): bool
    {
        if (isset($this->own[strtolower($name)])) {
            return false;
        }

        return null === $firstModifiers || (0 !== ($firstModifiers & Modifiers::ABSTRACT) && 0 === ($nextModifiers & Modifiers::ABSTRACT));
    }
}
