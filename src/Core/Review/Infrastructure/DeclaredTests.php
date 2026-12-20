<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use Intakt\Core\Review\Contract\Checkout;
use Intakt\Core\Review\Domain\ClaimedTestKind;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// Excluded, because it is a static lookup with no container service.
#[Exclude]
final readonly class DeclaredTests
{
    private const string TEST_CLASS = '/(?:Test|Tests|TestCase)$/';
    // Case-sensitive, because PHPUnit runs only methods whose names start with a lowercase `test`.
    private const string TEST_METHOD = '/^test/';
    private const string CLASS_KIND = 'class';
    private const array MODIFIERS = [T_PUBLIC, T_PROTECTED, T_PRIVATE, T_STATIC, T_ABSTRACT, T_FINAL];
    private const array NOT_RUN = [T_PROTECTED, T_PRIVATE, T_ABSTRACT];

    // Only a declaration of a PHPUnit-named test class or a public `test…` method of such a class proves a test exists, so a helper or a reference never does; the head's code is read, never loaded.
    public static function find(Checkout $checkout, string $target, ClaimedTestKind $kind = ClaimedTestKind::Either): DeclarationSearch
    {
        $parts = self::partsClaimedAs($target, $kind);

        if (null === $parts) {
            return DeclarationSearch::Uncertain;
        }

        [$class, $member] = $parts;
        $sources = DeclaredNames::sourcesMentioning($checkout, [$class ?? $member]);

        if (null === $sources) {
            return DeclarationSearch::Uncertain;
        }

        $all = [];
        $named = [];

        // Per source, because a method belongs to the class-like declared in its own file: a class of the same name in another file says nothing about it.
        foreach ($sources as $source) {
            $declarations = PhpDeclarations::in($source)->all();
            array_push($all, ...$declarations);
            array_push($named, ...array_filter($declarations, static fn (array $declaration): bool => self::isTheTarget($declaration, $class, $member) && self::isOfAClass($declarations, $declaration)));
        }

        return match (true) {
            [] === $named => DeclarationSearch::NotFound,
            1 === count($named) && $named[0]['certain'] && self::isDeclaredOnce($all, self::classOf($named[0])) && ('' === $member || self::runsEverywhere($sources, $member)) => DeclarationSearch::Declared,
            default => DeclarationSearch::Uncertain,
        };
    }

    // Null when the target reads as another kind than the finding names, because a class proves nothing about a missing method, nor a method about a missing class.
    /**
     * @return array{?string, string}|null
     */
    private static function partsClaimedAs(string $target, ClaimedTestKind $kind): ?array
    {
        $parts = self::partsOf($target);
        $readAs = '' === ($parts[1] ?? '') ? ClaimedTestKind::TestClass : ClaimedTestKind::TestMethod;

        return null === $parts || ClaimedTestKind::Either === $kind || $kind === $readAs ? $parts : null;
    }

    // A leading `\` is kept on the class, because `\CartTest` names the global class and must not match `Shop\CartTest`. A malformed target, or a bare one shaped both like a test class and a test method, has no single reading and gives null.
    /**
     * @return array{?string, string}|null
     */
    private static function partsOf(string $target): ?array
    {
        $plain = preg_replace('/\(\)$/', '', trim($target)) ?? '';
        $cut = strrpos($plain, '::');

        if (false !== $cut) {
            $class = substr($plain, 0, $cut);
            $method = substr($plain, $cut + 2);

            return '' === $class || '' === $method ? null : [$class, $method];
        }

        $asMethod = 1 === preg_match(self::TEST_METHOD, $plain);

        return match (true) {
            '' === $plain, $asMethod && 1 === preg_match(self::TEST_CLASS, $plain) => null,
            $asMethod => [null, $plain],
            default => [$plain, ''],
        };
    }

    /**
     * @param array{kind: string, name: string, certain: bool} $declaration
     */
    private static function isTheTarget(array $declaration, ?string $class, string $method): bool
    {
        $name = $declaration['name'];

        return match (true) {
            str_contains($name, '::') => 'method' === $declaration['kind'] && '' !== $method && self::isTestMember($name, $class, $method),
            default => null !== $class && '' === $method && self::CLASS_KIND === $declaration['kind'] && self::sameClass($name, $class) && 1 === preg_match(self::TEST_CLASS, $name),
        };
    }

    private static function isTestMember(string $name, ?string $class, string $method): bool
    {
        [$owner, $member] = explode('::', $name, 2);

        return 0 === strcasecmp($member, $method) && 1 === preg_match(self::TEST_METHOD, $member) && 1 === preg_match(self::TEST_CLASS, $owner) && (null === $class || self::sameClass($owner, $class));
    }

    // A method's owner must be a class of the same file, because an interface or a trait method is never run as it stands.
    /**
     * @param list<array{kind: string, name: string, certain: bool}> $declarations
     * @param array{kind: string, name: string, certain: bool}       $declaration
     */
    private static function isOfAClass(array $declarations, array $declaration): bool
    {
        if (!str_contains($declaration['name'], '::')) {
            return true;
        }

        $owner = self::classOf($declaration);

        return array_any($declarations, static fn (array $other): bool => self::CLASS_KIND === $other['kind'] && 0 === strcasecmp($other['name'], $owner));
    }

    /**
     * @param array{kind: string, name: string, certain: bool} $declaration
     */
    private static function classOf(array $declaration): string
    {
        return explode('::', $declaration['name'], 2)[0];
    }

    // Across the sources read, because a class and a trait or a second class of the same name in other files leave open which one runs.
    /**
     * @param list<array{kind: string, name: string, certain: bool}> $declarations
     */
    private static function isDeclaredOnce(array $declarations, string $class): bool
    {
        return 1 === count(array_filter($declarations, static fn (array $other): bool => in_array($other['kind'], PhpLooseScan::CLASS_LIKES, true) && 0 === strcasecmp($other['name'], $class)));
    }

    // A qualified target must match the whole name, because its namespace singles out one class; a short one matches the last part, because the reviewer named no namespace, and two classes of that short name leave the search uncertain.
    private static function sameClass(string $declared, string $class): bool
    {
        if (str_contains($class, '\\')) {
            return 0 === strcasecmp($declared, ltrim($class, '\\'));
        }

        $cut = strrpos($declared, '\\');

        return 0 === strcasecmp(false === $cut ? $declared : substr($declared, $cut + 1), $class);
    }

    // The declarations carry no visibility, so the sources are read again: PHPUnit runs only a public, concrete method. Any method of that name that is not, in any source read, leaves the test uncertain, which may keep a true refutation but never drops a finding wrongly.
    /**
     * @param list<string> $sources
     */
    private static function runsEverywhere(array $sources, string $method): bool
    {
        foreach ($sources as $source) {
            $tokens = PhpTokens::of($source);

            for ($i = 0, $last = $tokens->last(); $i <= $last; ++$i) {
                if (self::declaresUnrun($tokens, $i, $method)) {
                    return false;
                }
            }
        }

        return true;
    }

    private static function declaresUnrun(PhpTokens $tokens, int $i, string $method): bool
    {
        $name = $tokens->at($i)->is(T_FUNCTION) ? $tokens->functionNameAfter($i) : null;

        if (null === $name || 0 !== strcasecmp($tokens->at($name)->text, $method)) {
            return false;
        }

        for ($before = $tokens->previous($i); null !== $before && $tokens->is($before, self::MODIFIERS); $before = $tokens->previous($before)) {
            if ($tokens->is($before, self::NOT_RUN)) {
                return true;
            }
        }

        return false;
    }
}
