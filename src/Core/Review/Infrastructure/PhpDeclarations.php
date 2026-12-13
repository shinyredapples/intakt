<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

// The declarations of one PHP file, each with its kind, its fully qualified name and whether it surely exists, and the name scope of the file; excluded, because it is built per file, not by the container; only the tests build it until the checkout-wide lookup reads it (part 3 of #4851).
#[Exclude]
final readonly class PhpDeclarations
{
    private const string CLASS_TABLE = 'class-like';

    /**
     * @param list<array{kind: string, name: string, certain: bool}> $declarations
     */
    private function __construct(
        private array $declarations,
        private PhpNameScope $scope,
    ) {
    }

    public static function in(string $source): self
    {
        $tokens = PhpTokens::of($source);
        $scan = PhpLooseScan::of($tokens);

        return new self(
            self::uncertainWhenDeclaredTwice(self::uncertainUnlessParsed($scan->declarations(), $tokens)),
            $tokens->parses() && $scan->hasOneScope() ? PhpNameScope::of($scan->namespace(), $scan->imports()) : PhpNameScope::unknown(),
        );
    }

    /**
     * @return list<array{kind: string, name: string, certain: bool}>
     */
    public function all(): array
    {
        return $this->declarations;
    }

    public function scope(): PhpNameScope
    {
        return $this->scope;
    }

    // Because the loose scan of a file that does not parse may read a declaration PHP never makes.
    /**
     * @param list<array{kind: string, name: string, certain: bool}> $declarations
     *
     * @return list<array{kind: string, name: string, certain: bool}>
     */
    private static function uncertainUnlessParsed(array $declarations, PhpTokens $tokens): array
    {
        return array_map(static fn (array $declaration): array => [...$declaration, 'certain' => $tokens->parses() && $declaration['certain']], $declarations);
    }

    // Because only one of two declarations of the same name can run, and the scan cannot tell which; a member of a class-like declared twice too, because it is no more certain than its owner.
    /**
     * @param list<array{kind: string, name: string, certain: bool}> $declarations
     *
     * @return list<array{kind: string, name: string, certain: bool}>
     */
    private static function uncertainWhenDeclaredTwice(array $declarations): array
    {
        $counts = [];

        foreach ($declarations as $declaration) {
            [$table, $key] = self::symbolOf($declaration);
            $counts[$table][$key] = ($counts[$table][$key] ?? 0) + 1;
        }

        return array_map(static function (array $declaration) use ($counts): array {
            [$table, $key] = self::symbolOf($declaration);
            $owner = self::ownerOf($declaration);
            $ownerOnce = null === $owner || 1 === ($counts[self::CLASS_TABLE][$owner] ?? 0);

            return [...$declaration, 'certain' => $declaration['certain'] && 1 === $counts[$table][$key] && $ownerOnce];
        }, $declarations);
    }

    // The class-like a method or class constant belongs to, as PHP compares its name.
    /**
     * @param array{kind: string, name: string, certain: bool} $declaration
     */
    private static function ownerOf(array $declaration): ?string
    {
        $cut = strpos($declaration['name'], '::');

        return false === $cut ? null : strtolower(substr($declaration['name'], 0, $cut));
    }

    // The symbol table PHP keeps the name in and the name as PHP compares it there: class-likes share one table, and only a constant's own name keeps its letter case.
    /**
     * @param array{kind: string, name: string, certain: bool} $declaration
     *
     * @return array{string, string}
     */
    private static function symbolOf(array $declaration): array
    {
        $table = in_array($declaration['kind'], PhpLooseScan::CLASS_LIKES, true) ? self::CLASS_TABLE : $declaration['kind'];

        if ('constant' !== $declaration['kind']) {
            return [$table, strtolower($declaration['name'])];
        }

        $cut = max((int) strrpos($declaration['name'], '\\'), (int) strrpos($declaration['name'], ':'));

        return [$table, strtolower(substr($declaration['name'], 0, $cut)).substr($declaration['name'], $cut)];
    }
}
