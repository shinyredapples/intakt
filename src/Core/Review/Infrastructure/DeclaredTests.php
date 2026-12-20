<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use Intakt\Core\Review\Contract\Checkout;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// Excluded, because it is a static lookup with no container service.
#[Exclude]
final readonly class DeclaredTests
{
    private const string TEST_CLASS = '/(?:Test|Tests|TestCase)$/';
    private const string TEST_METHOD = '/^test/i';

    // Only a declaration of a PHPUnit-named test class or `test…` method proves a test exists, so a helper or a reference never does; the head's code is read, never loaded.
    public static function find(Checkout $checkout, string $target): DeclarationSearch
    {
        [$class, $method] = self::partsOf($target);
        $wanted = null === $class ? $method : $class;
        $declarations = DeclaredNames::declarationsMentioning($checkout, [$wanted]);

        if (null === $declarations) {
            return DeclarationSearch::Uncertain;
        }

        $named = array_values(array_filter($declarations, static fn (array $declaration): bool => self::isTheTarget($declaration, $class, $method)));

        return match (true) {
            [] === $named => DeclarationSearch::NotFound,
            1 === count($named) && $named[0]['certain'] => DeclarationSearch::Declared,
            default => DeclarationSearch::Uncertain,
        };
    }

    /**
     * @return array{?string, string}
     */
    private static function partsOf(string $target): array
    {
        $plain = ltrim(preg_replace('/\(\)$/', '', trim($target)) ?? '', '\\');
        $cut = strrpos($plain, '::');

        return false === $cut ? (1 === preg_match(self::TEST_METHOD, $plain) ? [null, $plain] : [$plain, '']) : [substr($plain, 0, $cut), substr($plain, $cut + 2)];
    }

    /**
     * @param array{kind: string, name: string, certain: bool} $declaration
     */
    private static function isTheTarget(array $declaration, ?string $class, string $method): bool
    {
        $name = $declaration['name'];

        return match (true) {
            str_contains($name, '::') => 'method' === $declaration['kind'] && '' !== $method && self::isTestMember($name, $class, $method),
            default => null !== $class && '' === $method && in_array($declaration['kind'], PhpLooseScan::CLASS_LIKES, true) && self::sameClass($name, $class) && 1 === preg_match(self::TEST_CLASS, $name),
        };
    }

    private static function isTestMember(string $name, ?string $class, string $method): bool
    {
        [$owner, $member] = explode('::', $name, 2);

        return 0 === strcasecmp($member, $method) && 1 === preg_match(self::TEST_METHOD, $member) && 1 === preg_match(self::TEST_CLASS, $owner) && (null === $class || self::sameClass($owner, $class));
    }

    // A qualified target must match the whole name; a short one the last part.
    private static function sameClass(string $declared, string $class): bool
    {
        if (str_contains($class, '\\')) {
            return 0 === strcasecmp($declared, $class);
        }

        $cut = strrpos($declared, '\\');

        return 0 === strcasecmp(false === $cut ? $declared : substr($declared, $cut + 1), $class);
    }
}
