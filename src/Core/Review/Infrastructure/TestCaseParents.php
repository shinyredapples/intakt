<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

// Excluded, because it is a static lookup with no container service.
#[Exclude]
final readonly class TestCaseParents
{
    private const array PARENT_NAMES = [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED];
    // A `…TestCase` parent, because PHPUnit's own and the framework test cases end so; a test under another parent stays uncertain, which keeps the finding.
    private const string TEST_CASE_PARENT = '/TestCase$/i';

    // By short name, because the tokens carry no namespace: a second class of that short name in the same file must extend a test case too, which may keep a true refutation but never drops a finding wrongly.
    /**
     * @param list<string> $classes
     */
    public static function lackedByAnyOf(PhpTokens $tokens, array $classes): bool
    {
        $shortNames = array_map(static fn (string $class): string => strtolower(array_last(explode('\\', $class))), $classes);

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
}
