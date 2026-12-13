<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use Intakt\Core\Review\Contract\Checkout;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// Tells from a head's checkout alone, unchanged files included, whether a name a finding calls missing is declared there; files are tokenized and never run. Excluded, because it is built per search, not by the container; only the tests build it until the verdict step uses it (issue #4848).
#[Exclude]
final readonly class DeclaredNames
{
    private const string PHP_EXTENSION = '.php';

    // The cited path is the file the finding cites, because its namespace and imports give the name its meaning.
    public static function find(Checkout $checkout, SoughtName $sought, string $citedPath): DeclarationSearch
    {
        $candidates = PhpNameScope::of(self::declarationsOf($checkout, $citedPath))->qualify($sought);

        if (null === $candidates) {
            return DeclarationSearch::Uncertain;
        }

        $declarations = self::declarationsNamed($checkout, $candidates);

        if (null === $declarations) {
            return DeclarationSearch::Uncertain;
        }

        foreach ($candidates as $candidate) {
            $found = self::searchFor($declarations, $sought, $candidate);

            if (DeclarationSearch::NotFound !== $found) {
                return $found;
            }
        }

        return DeclarationSearch::NotFound;
    }

    private static function declarationsOf(Checkout $checkout, string $path): ?PhpDeclarations
    {
        $source = self::isPhp($path) ? CheckedOutFile::contentBehindNoLinkOf($checkout, $path) : null;

        return null === $source ? null : PhpDeclarations::of($source);
    }

    // Null when a directory or a PHP file that may hold the name cannot be read, because a declaration there could be a second one.
    /**
     * @param list<string> $candidates
     *
     * @return list<PhpDeclaration>|null
     */
    private static function declarationsNamed(Checkout $checkout, array $candidates): ?array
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
                array_push($found, ...PhpDeclarations::of($source)->declarations());
            }
        }

        return $found;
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

    // The cited file and the scanned ones are told apart by one rule, so a file found by its full name is also read for its local names.
    private static function isPhp(string $path): bool
    {
        return str_ends_with(strtolower($path), self::PHP_EXTENSION);
    }

    // Only the resolved name's last part is looked for, because an import may rename the name the finding spells.
    /**
     * @param list<string> $candidates
     */
    private static function mentionsAny(string $source, array $candidates): bool
    {
        $lower = strtolower($source);

        return array_any($candidates, static fn (string $name): bool => str_contains($lower, strtolower(PhpDeclaration::lastPartOf($name))));
    }

    /**
     * @param list<PhpDeclaration> $declarations
     */
    private static function searchFor(array $declarations, SoughtName $sought, string $candidate): DeclarationSearch
    {
        $named = array_values(array_filter(
            $declarations,
            static fn (PhpDeclaration $declaration): bool => null === $declaration->member && self::sameGroup($declaration, $sought) && $declaration->isNamed($candidate),
        ));

        if ([] === $named) {
            return DeclarationSearch::NotFound;
        }

        // Two declarations of one name mean a conditional or a broken checkout, so neither proves anything.
        if (count($named) > 1 || !$named[0]->certain) {
            return DeclarationSearch::Uncertain;
        }

        if (!self::fitsKind($named[0], $sought)) {
            return DeclarationSearch::NotFound;
        }

        return null === $sought->member ? DeclarationSearch::Declared : self::memberOf($declarations, $named[0], $sought);
    }

    // A member claim searches class-likes, a standalone claim the functions or constants, so a class and a function of one name do not count as a double.
    private static function sameGroup(PhpDeclaration $declaration, SoughtName $sought): bool
    {
        return $sought->isStandalone() ? $declaration->kind === $sought->kind : $declaration->isClassLike();
    }

    private static function fitsKind(PhpDeclaration $declaration, SoughtName $sought): bool
    {
        return match (true) {
            $sought->isStandalone() => true,
            'type' === $sought->kind || '' === $sought->kind || null !== $sought->member => true,
            default => $declaration->kind === $sought->kind,
        };
    }

    // A member declared twice passes PHP's parser but stops the class from loading, so it proves nothing.
    /**
     * @param list<PhpDeclaration> $declarations
     */
    private static function memberOf(array $declarations, PhpDeclaration $owner, SoughtName $sought): DeclarationSearch
    {
        $kind = PhpDeclaration::CONSTANT_KIND === $sought->kind ? PhpDeclaration::CONSTANT_KIND : PhpDeclaration::METHOD_KIND;

        $found = count(array_filter($declarations, static fn (PhpDeclaration $declaration): bool => $kind === $declaration->kind
            && null !== $declaration->member
            && 0 === strcasecmp($declaration->name, $owner->name)
            && (PhpDeclaration::METHOD_KIND === $kind ? 0 === strcasecmp($declaration->member, (string) $sought->member) : $declaration->member === $sought->member)));

        return match ($found) {
            0 => DeclarationSearch::NotFound,
            1 => DeclarationSearch::Declared,
            default => DeclarationSearch::Uncertain,
        };
    }
}
