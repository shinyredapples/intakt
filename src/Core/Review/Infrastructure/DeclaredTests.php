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
    private const array PARENT_NAMES = [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED];
    // A `…TestCase` parent, because PHPUnit's own and the framework test cases end so; a test under another parent stays uncertain, which keeps the finding.
    private const string TEST_CASE_PARENT = '/TestCase$/i';

    // Only a declaration of a PHPUnit-named test class that extends a test case, or a public `test…` method of such a class, proves a test exists, so a helper, a production class named like a test or a reference never does; the head's code is read, never loaded.
    public static function find(Checkout $checkout, string $target, ClaimedTestKind $kind): DeclarationSearch
    {
        $parts = self::partsClaimedAs($target, $kind);

        if (null === $parts) {
            return DeclarationSearch::Uncertain;
        }

        [$class, $member] = $parts;
        // Per source, because a method belongs to the class-like declared in its own file: a class of the same name in another file says nothing about it.
        $read = DeclaredNames::readSourcesMentioning($checkout, [$class ?? $member], static fn (string $source): array => self::readOf($source, $class, $member));

        if (null === $read) {
            return DeclarationSearch::Uncertain;
        }

        $all = array_merge(...array_column($read, 'all'));
        $named = array_merge(...array_column($read, 'named'));

        if ([] === $named) {
            return DeclarationSearch::NotFound;
        }

        $owners = null === $class ? DeclaredNames::declarationsMentioning($checkout, [self::classOf($named[0])]) : $all;
        // The reviewer's class as named, because a short name declared in two namespaces leaves open which one the finding means; a bare method's owner is matched by its whole name.
        $owner = $class ?? '\\'.self::classOf($named[0]);

        return 1 === count($named) && $named[0]['certain'] && null !== $owners && self::isDeclaredOnce($owners, $owner) && !in_array(true, array_column($read, 'unrun'), true) && !in_array(true, array_column($read, 'untested'), true)
            ? DeclarationSearch::Declared
            : DeclarationSearch::Uncertain;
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

    // Only the declarations, whether a method of the name is not run and whether a found class extends no test case are kept, so the source text is let go before the next file is read.
    /**
     * @return array{all: list<array{kind: string, name: string, certain: bool}>, named: list<array{kind: string, name: string, certain: bool}>, unrun: bool, untested: bool}
     */
    private static function readOf(string $source, ?string $class, string $member): array
    {
        $declarations = PhpDeclarations::in($source)->all();
        $named = array_values(array_filter($declarations, static fn (array $declaration): bool => self::isTheTarget($declaration, $class, $member) && self::isOfAClass($declarations, $declaration)));
        $tokens = PhpTokens::of($source);

        return [
            'all' => $declarations,
            'named' => $named,
            'unrun' => '' !== $member && self::declaresUnrunIn($tokens, $member),
            'untested' => self::extendsNoTestCase($tokens, array_map(self::classOf(...), $named)),
        ];
    }

    // By short name, because the tokens carry no namespace: a second class of that short name in the same file must extend a test case too, which may keep a true refutation but never drops a finding wrongly.
    /**
     * @param list<string> $owners
     */
    private static function extendsNoTestCase(PhpTokens $tokens, array $owners): bool
    {
        $shortNames = array_map(static fn (string $owner): string => strtolower((string) array_last(explode('\\', $owner))), $owners);

        for ($i = 0, $last = $tokens->last(); $i <= $last && [] !== $shortNames; ++$i) {
            $name = $tokens->at($i)->is(T_CLASS) ? $tokens->declaredNameAfter($i) : null;

            if (null !== $name && in_array(strtolower($tokens->at($name)->text), $shortNames, true) && !self::extendsATestCase($tokens, $name)) {
                return true;
            }
        }

        return false;
    }

    private static function extendsATestCase(PhpTokens $tokens, int $name): bool
    {
        $extends = $tokens->next($name);
        $parent = null !== $extends && $tokens->is($extends, [T_EXTENDS]) ? $tokens->next($extends) : null;

        return null !== $parent && $tokens->is($parent, self::PARENT_NAMES) && 1 === preg_match(self::TEST_CASE_PARENT, $tokens->at($parent)->text);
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

    // Across every source that mentions the class, because a class and a trait or a second class of the same name in other files leave open which one runs; a bare method target searched the method's name, so its owner is searched again by the owner's name.
    /**
     * @param list<array{kind: string, name: string, certain: bool}> $declarations
     */
    private static function isDeclaredOnce(array $declarations, string $class): bool
    {
        return 1 === count(array_filter($declarations, static fn (array $other): bool => in_array($other['kind'], PhpLooseScan::CLASS_LIKES, true) && self::sameClass($other['name'], $class)));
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

    // The declarations carry no visibility, so the source's tokens are read too: PHPUnit runs only a public, concrete method. Any method of that name that is not, in any source read, leaves the test uncertain, which may keep a true refutation but never drops a finding wrongly.
    private static function declaresUnrunIn(PhpTokens $tokens, string $method): bool
    {
        for ($i = 0, $last = $tokens->last(); $i <= $last; ++$i) {
            if (self::declaresUnrun($tokens, $i, $method)) {
                return true;
            }
        }

        return false;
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
