<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\Infrastructure;

use Intakt\Core\Review\Infrastructure\PhpImports;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(PhpImports::class)]
final class PhpImportsTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function classImports(): iterable
    {
        yield 'a class under its last part' => ['Shop\Money', 'Money', 'Shop\Money'];
        yield 'a fully qualified class' => ['\Shop\Money', 'Money', 'Shop\Money'];
        yield 'a class under its alias' => ['Shop\Money as Cash', 'Cash', 'Shop\Money'];
        yield 'a class alias in upper case' => ['Shop\Money AS Cash', 'Cash', 'Shop\Money'];
        yield 'a class alias across lines' => ["Shop\\Money\n    as   Cash", 'Cash', 'Shop\Money'];
        yield 'the second of a list' => ['Shop\Money, Shop\Cart as Basket', 'Basket', 'Shop\Cart'];
        yield 'a member of a group' => ['Shop\{Money, Cart as Basket}', 'Basket', 'Shop\Cart'];
        yield 'a group with spaces before its brace' => ['Shop \ {Money}', 'Money', 'Shop\Money'];
        yield 'a group with a trailing comma' => ['Shop\{Money, Cart,}', 'Cart', 'Shop\Cart'];
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function functionImports(): iterable
    {
        yield 'a function' => ['function Lib\helper', 'helper', 'Lib\helper'];
        yield 'a function under its alias in upper case' => ['FUNCTION \Lib\helper AS run', 'run', 'Lib\helper'];
        yield 'a function group' => ['function Lib\{helper as run}', 'run', 'Lib\helper'];
        yield 'a function inside a mixed group' => ['Lib\{Cart, function helper}', 'helper', 'Lib\helper'];
    }

    #[DataProvider('classImports')]
    public function testAClassImportNamesItsClassUnderItsAlias(string $statement, string $alias, string $name): void
    {
        self::assertSame($name, PhpImports::none()->with($statement)->nameFor(PhpImports::CLASS_TYPE, $alias));
    }

    #[DataProvider('functionImports')]
    public function testAFunctionImportNamesItsFunctionUnderItsAlias(string $statement, string $alias, string $name): void
    {
        self::assertSame($name, PhpImports::none()->with($statement)->nameFor(PhpImports::FUNCTION_TYPE, $alias));
    }

    public function testAFunctionListGivesItsTypeWordToEveryItem(): void
    {
        $imports = PhpImports::none()->with('function Lib\a, Lib\b');

        self::assertSame(
            ['Lib\a', 'Lib\b', null],
            [
                $imports->nameFor(PhpImports::FUNCTION_TYPE, 'a'),
                $imports->nameFor(PhpImports::FUNCTION_TYPE, 'b'),
                $imports->nameFor(PhpImports::CLASS_TYPE, 'b'),
            ],
        );
    }

    public function testAConstantListGivesItsTypeWordToEveryItem(): void
    {
        $imports = PhpImports::none()->with('const A\X, A\Y');

        self::assertSame(
            ['A\X', 'A\Y'],
            [$imports->nameFor(PhpImports::CONSTANT_TYPE, 'X'), $imports->nameFor(PhpImports::CONSTANT_TYPE, 'Y')],
        );
    }

    public function testAConstantImportNamesItsConstantUnderItsAlias(): void
    {
        self::assertSame('Lib\LIMIT', PhpImports::none()->with('const Lib\LIMIT as MAX')->nameFor(PhpImports::CONSTANT_TYPE, 'MAX'));
    }

    public function testAClassOrFunctionAliasMatchesInAnyLetterCase(): void
    {
        $imports = PhpImports::none()->with('Shop\Money as Cash')->with('function Lib\helper');

        self::assertSame(
            ['Shop\Money', 'Lib\helper'],
            [$imports->nameFor(PhpImports::CLASS_TYPE, 'CASH'), $imports->nameFor(PhpImports::FUNCTION_TYPE, 'Helper')],
        );
    }

    public function testAConstantAliasMatchesOnlyInItsOwnLetterCase(): void
    {
        self::assertNull(PhpImports::none()->with('const Lib\LIMIT as MAX')->nameFor(PhpImports::CONSTANT_TYPE, 'max'));
    }

    public function testAnImportOfOneKindIsNoImportOfAnother(): void
    {
        $imports = PhpImports::none()->with('function Lib\Cart');

        self::assertSame(
            [null, null],
            [$imports->nameFor(PhpImports::CLASS_TYPE, 'Cart'), $imports->nameFor(PhpImports::CONSTANT_TYPE, 'Cart')],
        );
    }

    public function testALaterStatementAddsToTheEarlierImports(): void
    {
        $imports = PhpImports::none()->with('Shop\Money')->with('Shop\Cart');

        self::assertSame(
            ['Shop\Money', 'Shop\Cart'],
            [$imports->nameFor(PhpImports::CLASS_TYPE, 'Money'), $imports->nameFor(PhpImports::CLASS_TYPE, 'Cart')],
        );
    }

    public function testACommentBetweenTokensIsIgnored(): void
    {
        $imports = PhpImports::none()->with('Shop\Money /* currency */ as Cash, Shop\Cart // cart'."\n");

        self::assertSame(
            ['Shop\Money', 'Shop\Cart'],
            [$imports->nameFor(PhpImports::CLASS_TYPE, 'Cash'), $imports->nameFor(PhpImports::CLASS_TYPE, 'Cart')],
        );
    }

    public function testALineCommentEndsAtALoneCarriageReturn(): void
    {
        $imports = PhpImports::none()->with("Shop\\Money, // currency\r Shop\\Cart as Basket");

        self::assertSame(
            ['Shop\Money', 'Shop\Cart'],
            [$imports->nameFor(PhpImports::CLASS_TYPE, 'Money'), $imports->nameFor(PhpImports::CLASS_TYPE, 'Basket')],
        );
    }

    public function testACommentInsideAGroupIsIgnored(): void
    {
        $imports = PhpImports::none()->with('Shop\{Money /* m */ as Cash, # c'."\n".' Cart}');

        self::assertSame(
            ['Shop\Money', 'Shop\Cart'],
            [$imports->nameFor(PhpImports::CLASS_TYPE, 'Cash'), $imports->nameFor(PhpImports::CLASS_TYPE, 'Cart')],
        );
    }

    public function testNoImportsNameNothing(): void
    {
        self::assertNull(PhpImports::none()->nameFor(PhpImports::CLASS_TYPE, 'Money'));
    }
}
