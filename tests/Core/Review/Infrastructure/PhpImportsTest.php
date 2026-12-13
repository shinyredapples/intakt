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
     * @return iterable<string, array{string, string, string, string}>
     */
    public static function imports(): iterable
    {
        yield 'a class under its last part' => ['Shop\Money', PhpImports::CLASS_TYPE, 'Money', 'Shop\Money'];
        yield 'a fully qualified class' => ['\Shop\Money', PhpImports::CLASS_TYPE, 'Money', 'Shop\Money'];
        yield 'a class under its alias' => ['Shop\Money as Cash', PhpImports::CLASS_TYPE, 'Cash', 'Shop\Money'];
        yield 'a class alias in upper case' => ['Shop\Money AS Cash', PhpImports::CLASS_TYPE, 'Cash', 'Shop\Money'];
        yield 'a class alias across lines' => ["Shop\\Money\n    as   Cash", PhpImports::CLASS_TYPE, 'Cash', 'Shop\Money'];
        yield 'a function' => ['function Lib\helper', PhpImports::FUNCTION_TYPE, 'helper', 'Lib\helper'];
        yield 'a function under its alias in upper case' => ['FUNCTION \Lib\helper AS run', PhpImports::FUNCTION_TYPE, 'run', 'Lib\helper'];
        yield 'a constant' => ['const Lib\LIMIT as MAX', PhpImports::CONSTANT_TYPE, 'MAX', 'Lib\LIMIT'];
        yield 'the second of a list' => ['Shop\Money, Shop\Cart as Basket', PhpImports::CLASS_TYPE, 'Basket', 'Shop\Cart'];
        yield 'a member of a group' => ['Shop\{Money, Cart as Basket}', PhpImports::CLASS_TYPE, 'Basket', 'Shop\Cart'];
        yield 'a group with spaces before its brace' => ['Shop \ {Money}', PhpImports::CLASS_TYPE, 'Money', 'Shop\Money'];
        yield 'a group with a trailing comma' => ['Shop\{Money, Cart,}', PhpImports::CLASS_TYPE, 'Cart', 'Shop\Cart'];
        yield 'a function group' => ['function Lib\{helper as run}', PhpImports::FUNCTION_TYPE, 'run', 'Lib\helper'];
        yield 'a function inside a mixed group' => ['Lib\{Cart, function helper}', PhpImports::FUNCTION_TYPE, 'helper', 'Lib\helper'];
    }

    #[DataProvider('imports')]
    public function testAnImportStatementNamesItsNameUnderItsAlias(string $statement, string $type, string $alias, string $name): void
    {
        self::assertSame($name, PhpImports::none()->with($statement)->nameFor($type, $alias));
    }

    public function testAClassOrFunctionAliasMatchesInAnyLetterCase(): void
    {
        $imports = PhpImports::none()->with('Shop\Money as Cash, function Lib\helper');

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

    public function testNoImportsNameNothing(): void
    {
        self::assertNull(PhpImports::none()->nameFor(PhpImports::CLASS_TYPE, 'Money'));
    }
}
