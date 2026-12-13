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

    // $citedPath is the file the finding cites, whose namespace and imports give the name its meaning.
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
        $source = str_ends_with($path, self::PHP_EXTENSION) ? CheckedOutFile::contentBehindNoLinkOf($checkout, $path) : null;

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

        // The resolved name's last part, because an import may rename the name the finding spells.
        $shorts = array_map(static fn (string $name): string => strtolower(preg_replace('/^.*\\\\/', '', $name) ?? ''), $candidates);
        $found = [];

        foreach ($fileNames->namesOfFiles() as $name) {
            foreach (str_ends_with(strtolower($name), self::PHP_EXTENSION) ? $fileNames->pathsNamed($name) : [] as $path) {
                $source = CheckedOutFile::contentBehindNoLinkOf($checkout, $path);

                if (null === $source) {
                    return null;
                }

                if (array_any($shorts, static fn (string $short): bool => str_contains(strtolower($source), $short))) {
                    array_push($found, ...PhpDeclarations::of($source)->declarations());
                }
            }
        }

        return $found;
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

        // Two declarations of one name mean a conditional or a broken checkout, so neither proves anything.
        if ([] === $named) {
            return DeclarationSearch::NotFound;
        }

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

    /**
     * @param list<PhpDeclaration> $declarations
     */
    private static function memberOf(array $declarations, PhpDeclaration $owner, SoughtName $sought): DeclarationSearch
    {
        $kind = PhpDeclaration::CONSTANT_KIND === $sought->kind ? PhpDeclaration::CONSTANT_KIND : PhpDeclaration::METHOD_KIND;

        $found = array_any($declarations, static fn (PhpDeclaration $declaration): bool => $kind === $declaration->kind
            && null !== $declaration->member
            && 0 === strcasecmp($declaration->name, $owner->name)
            && (PhpDeclaration::METHOD_KIND === $kind ? 0 === strcasecmp($declaration->member, (string) $sought->member) : $declaration->member === $sought->member));

        return $found ? DeclarationSearch::Declared : DeclarationSearch::NotFound;
    }
}
