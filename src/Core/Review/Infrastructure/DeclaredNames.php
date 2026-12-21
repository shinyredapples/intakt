<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use Intakt\Core\Review\Contract\Checkout;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// Excluded, because it is a static lookup with no container service.
#[Exclude]
final readonly class DeclaredNames
{
    private const string PHP_EXTENSION = '.php';
    private const string CONSTANT_KIND = 'constant';
    private const string METHOD_KIND = 'method';

    // The cited path is the file the finding cites, because its namespace and imports give the name its meaning.
    public static function find(Checkout $checkout, SoughtName $sought, string $citedPath): DeclarationSearch
    {
        $candidates = self::scopeOf($checkout, $citedPath)->qualify($sought);

        if (null === $candidates) {
            return DeclarationSearch::Uncertain;
        }

        $declarations = self::declarationsMentioning($checkout, $candidates);

        if (null === $declarations) {
            return DeclarationSearch::Uncertain;
        }

        // Every candidate is searched before one proves anything, so an uncertain match behind an earlier proof still counts.
        $results = array_map(static fn (string $candidate): DeclarationSearch => self::searchFor($declarations, $sought, $candidate), $candidates);

        return match (true) {
            in_array(DeclarationSearch::Uncertain, $results, true) => DeclarationSearch::Uncertain,
            in_array(DeclarationSearch::Declared, $results, true) => DeclarationSearch::Declared,
            default => DeclarationSearch::NotFound,
        };
    }

    // Null when a directory or a PHP file cannot be read, because the unread file may hold the declaration. Each source is read into what the caller keeps of it before the next one is read, so a common name never holds the checkout's text in memory.
    /**
     * @template T
     *
     * @param list<string>        $candidates
     * @param callable(string): T $read
     *
     * @return list<T>|null
     */
    public static function readSourcesMentioning(Checkout $checkout, array $candidates, callable $read): ?array
    {
        $fileNames = CheckoutFileNames::in($checkout->root());

        if (!$fileNames instanceof CheckoutFileNames) {
            return null;
        }

        $found = [];

        foreach (self::phpPaths($fileNames) as $path) {
            $source = CheckedOutFile::contentBehindNoLinkOf($checkout, $path);

            if (null === $source) {
                return null;
            }

            if (self::mentionsAny($source, $candidates)) {
                $found[] = $read($source);
            }
        }

        return $found;
    }

    // Null when a directory or a PHP file that may hold the name cannot be read, because a declaration there could be a second one.
    /**
     * @param list<string> $candidates
     *
     * @return list<array{kind: string, name: string, certain: bool}>|null
     */
    public static function declarationsMentioning(Checkout $checkout, array $candidates): ?array
    {
        $perSource = self::readSourcesMentioning($checkout, $candidates, static fn (string $source): array => PhpDeclarations::in($source)->all());

        return null === $perSource ? null : array_merge(...$perSource);
    }

    private static function scopeOf(Checkout $checkout, string $path): PhpNameScope
    {
        $source = self::isPhp($path) ? CheckedOutFile::contentBehindNoLinkOf($checkout, $path) : null;

        return null === $source ? PhpNameScope::unknown() : PhpDeclarations::in($source)->scope();
    }

    // The cited file and the scanned ones are told apart by one rule, so a file found by its full name is also read for its local names.
    private static function isPhp(string $path): bool
    {
        return str_ends_with(strtolower($path), self::PHP_EXTENSION);
    }

    /**
     * @return list<string>
     */
    private static function phpPaths(CheckoutFileNames $fileNames): array
    {
        $paths = [];

        foreach ($fileNames->namesOfFiles() as $name) {
            if (self::isPhp($name)) {
                array_push($paths, ...$fileNames->pathsNamed($name));
            }
        }

        return $paths;
    }

    // Only the resolved name's last part is looked for, because an import may rename the name the finding spells.
    /**
     * @param list<string> $candidates
     */
    private static function mentionsAny(string $source, array $candidates): bool
    {
        $lower = strtolower($source);

        return array_any($candidates, static fn (string $name): bool => str_contains($lower, strtolower(self::lastPartOf($name))));
    }

    private static function lastPartOf(string $name): string
    {
        $cut = strrpos($name, '\\');

        return false === $cut ? $name : substr($name, $cut + 1);
    }

    /**
     * @param list<array{kind: string, name: string, certain: bool}> $declarations
     */
    private static function searchFor(array $declarations, SoughtName $sought, string $candidate): DeclarationSearch
    {
        $named = array_values(array_filter(
            $declarations,
            static fn (array $declaration): bool => !str_contains($declaration['name'], '::') && self::sameGroup($declaration, $sought) && self::isNamed($declaration, $candidate),
        ));

        if ([] === $named) {
            return DeclarationSearch::NotFound;
        }

        // Two declarations of one name mean a conditional or a broken checkout, so neither proves anything.
        if (count($named) > 1 || !$named[0]['certain']) {
            return DeclarationSearch::Uncertain;
        }

        if (!self::fitsKind($named[0], $sought)) {
            return DeclarationSearch::NotFound;
        }

        return null === $sought->member ? DeclarationSearch::Declared : self::memberOf($declarations, $named[0], $sought);
    }

    // A member claim searches class-likes, a standalone claim the functions or constants, so a class and a function of one name do not count as a double.
    /**
     * @param array{kind: string, name: string, certain: bool} $declaration
     */
    private static function sameGroup(array $declaration, SoughtName $sought): bool
    {
        return $sought->isStandalone() ? $declaration['kind'] === $sought->kind : in_array($declaration['kind'], PhpLooseScan::CLASS_LIKES, true);
    }

    // Class-likes, functions and methods compare without letter case, as PHP does; a constant keeps the case of its own name, but not of its namespace.
    /**
     * @param array{kind: string, name: string, certain: bool} $declaration
     */
    private static function isNamed(array $declaration, string $qualified): bool
    {
        return self::CONSTANT_KIND === $declaration['kind'] ? self::sameConstant($declaration['name'], $qualified) : 0 === strcasecmp($declaration['name'], $qualified);
    }

    private static function sameConstant(string $left, string $right): bool
    {
        $cut = max((int) strrpos($left, '\\'), (int) strrpos($left, ':'));
        $otherCut = max((int) strrpos($right, '\\'), (int) strrpos($right, ':'));

        return strtolower(substr($left, 0, $cut)) === strtolower(substr($right, 0, $otherCut)) && substr($left, $cut) === substr($right, $otherCut);
    }

    /**
     * @param array{kind: string, name: string, certain: bool} $declaration
     */
    private static function fitsKind(array $declaration, SoughtName $sought): bool
    {
        return match (true) {
            $sought->isStandalone() => true,
            'type' === $sought->kind || '' === $sought->kind || null !== $sought->member => true,
            default => $declaration['kind'] === $sought->kind,
        };
    }

    // A member declared twice passes PHP's parser but stops the class from loading, so it proves nothing.
    /**
     * @param list<array{kind: string, name: string, certain: bool}> $declarations
     * @param array{kind: string, name: string, certain: bool}       $owner
     */
    private static function memberOf(array $declarations, array $owner, SoughtName $sought): DeclarationSearch
    {
        // A claim without a kind word reaches here only with a call marker, so it names a method; any other kind word (a function) is no member kind and nothing proves it.
        $kind = match ($sought->kind) {
            self::CONSTANT_KIND => self::CONSTANT_KIND,
            self::METHOD_KIND, '' => self::METHOD_KIND,
            default => null,
        };

        if (null === $kind) {
            return DeclarationSearch::NotFound;
        }

        $wanted = $owner['name'].'::'.$sought->member;

        $found = count(array_filter($declarations, static fn (array $declaration): bool => $kind === $declaration['kind']
            && str_contains($declaration['name'], '::')
            && self::isNamed($declaration, $wanted)));

        return match ($found) {
            0 => DeclarationSearch::NotFound,
            1 => DeclarationSearch::Declared,
            default => DeclarationSearch::Uncertain,
        };
    }
}
