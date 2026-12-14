<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\Infrastructure;

use Intakt\Core\Review\Infrastructure\PhpBlocks;
use Intakt\Core\Review\Infrastructure\PhpImports;
use Intakt\Core\Review\Infrastructure\PhpLooseScan;
use Intakt\Core\Review\Infrastructure\PhpTokens;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

// Fed loose tokens (no parser), because the scan must also read a file that does not parse, where a reserved word used as a name keeps its keyword token.
#[CoversClass(PhpLooseScan::class)]
#[CoversClass(PhpBlocks::class)]
#[UsesClass(PhpTokens::class)]
#[UsesClass(PhpImports::class)]
final class PhpLooseScanTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function sourcesWithoutDeclarations(): iterable
    {
        yield 'a call' => ['<?php cart(); Cart::create();'];
        yield 'a class import' => ['<?php use Shop\Cart;'];
        yield 'a function import' => ['<?php use function Shop\helper;'];
        yield 'a group import with function and const items' => ['<?php use Shop\{function helper, const LIMIT, Cart};'];
        yield 'a class constant reference' => ['<?php $name = Cart::class;'];
        yield 'a line comment' => ["<?php // class Cart {}\n"];
        yield 'a doc comment' => ['<?php /** function helper() {} */'];
        yield 'a string' => ['<?php $code = \'class Cart {}\';'];
        yield 'a heredoc' => ["<?php \$code = <<<PHP\nclass Cart {}\nPHP;\n"];
        yield 'an anonymous class' => ['<?php $cart = new class { public function save(): void {} };'];
        yield 'a closure and an arrow function' => ['<?php $save = function () {}; $total = fn () => 1;'];
        yield 'a named argument spelled as a keyword' => ['<?php foo(class: 1, enum: 2, interface: 3);'];
    }

    #[DataProvider('sourcesWithoutDeclarations')]
    public function testCodeThatOnlyMentionsANameDeclaresNothing(string $source): void
    {
        self::assertSame([], $this->scanOf($source)->declarations());
    }

    public function testANamedArgumentSpelledClassLeavesTheClassAfterItVisibleAndUncertain(): void
    {
        self::assertSame(
            [['kind' => 'class', 'name' => 'Cart', 'certain' => false]],
            $this->scanOf('<?php foo(class: 1); class Cart {}')->declarations(),
        );
    }

    public function testAnAttributeArgumentSpelledClassLeavesTheClassAndItsMethodCertain(): void
    {
        self::assertSame(
            [['kind' => 'class', 'name' => 'Cart', 'certain' => true], ['kind' => 'method', 'name' => 'Cart::save', 'certain' => true]],
            $this->scanOf('<?php #[Entity(class: Product::class)] final class Cart { public function save(): void {} }')->declarations(),
        );
    }

    #[TestWith(['<?php ; class Cart {}'])]
    #[TestWith(['<?php declare(strict_types=1); ; class Cart {}'])]
    #[TestWith(['<?php namespace { ; class Cart {} }'])]
    public function testAClassAfterATopLevelEmptyStatementIsSeenAndUncertain(string $source): void
    {
        self::assertSame([['kind' => 'class', 'name' => 'Cart', 'certain' => false]], $this->scanOf($source)->declarations());
    }

    #[TestWith(['<?php class Cart {}'])]
    #[TestWith(["<?php ?>\n<?php class Cart {}"])]
    #[TestWith(['<?php declare(strict_types=1); use Shop\Money; class Cart {}'])]
    public function testAClassAfterNothingButEndedStatementsIsCertain(string $source): void
    {
        self::assertSame([['kind' => 'class', 'name' => 'Cart', 'certain' => true]], $this->scanOf($source)->declarations());
    }

    public function testAConstantWhoseClosureEndsInABraceLeavesTheClassAfterItCertain(): void
    {
        self::assertSame(
            [['kind' => 'constant', 'name' => 'BOOT', 'certain' => true], ['kind' => 'class', 'name' => 'Cart', 'certain' => true]],
            $this->scanOf('<?php const BOOT = static function () { return 1; }; class Cart {}')->declarations(),
        );
    }

    public function testAClosingTagEndsAnImportAndADeclareLikeASemicolon(): void
    {
        $scan = $this->scanOf("<?php declare(strict_types=1) ?>\n<?php use Shop\\Money ?>\n<?php class Cart {}");

        self::assertSame([['kind' => 'class', 'name' => 'Cart', 'certain' => true]], $scan->declarations());
        self::assertSame('Shop\Money', $scan->imports()->nameFor(PhpImports::CLASS_TYPE, 'Money'));
    }

    public function testATraitUseWithAnAdaptationBlockStaysInsideItsClass(): void
    {
        $scan = $this->scanOf('<?php class Cart { use Totals { total as protected sum; } public function save() {} } function helper() {}');

        self::assertSame(
            [['kind' => 'class', 'name' => 'Cart', 'certain' => true], ['kind' => 'method', 'name' => 'Cart::save', 'certain' => true], ['kind' => 'function', 'name' => 'helper', 'certain' => true]],
            $scan->declarations(),
        );
        self::assertTrue($scan->hasOneScope());
    }

    public function testAMethodOfAnAnonymousClassBelongsToNoNamedClass(): void
    {
        self::assertSame(
            [['kind' => 'class', 'name' => 'Cart', 'certain' => true], ['kind' => 'method', 'name' => 'Cart::make', 'certain' => true]],
            $this->scanOf('<?php class Cart { public function make() { return new class (fn () => 1) { public function inner() {} }; } }')->declarations(),
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function anonymousClassesWithBracedArguments(): iterable
    {
        yield 'a closure with a statement in its body' => ['new class(function () { return 1; })'];
        yield 'another anonymous class' => ['new class(new class {})'];
        yield 'another anonymous class with a statement in its method' => ['new class(new class { public function run() { return 1; } })'];
    }

    #[DataProvider('anonymousClassesWithBracedArguments')]
    public function testAMethodOfAnAnonymousClassWithBracedArgumentsIsNoStandaloneFunction(string $anonymousClass): void
    {
        self::assertSame(
            [['kind' => 'class', 'name' => 'Cart', 'certain' => true], ['kind' => 'method', 'name' => 'Cart::make', 'certain' => true]],
            $this->scanOf('<?php class Cart { public function make() { return '.$anonymousClass.' { public function save() {} }; } }')->declarations(),
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function punctuationInsideStringsAndMarkup(): iterable
    {
        yield 'a closing brace in an interpolated string' => ['echo "$x}";'];
        yield 'an opening brace in an interpolated string' => ['echo "$x{";'];
        yield 'a semicolon in an interpolated string' => ['echo "$x;";'];
        yield 'braced interpolation' => ['echo "{$x} and ${y} and {$z[\'}\']}";'];
        yield 'a closing brace in a heredoc' => ["echo <<<TXT\n\$x}\nTXT;\n"];
        yield 'a closing brace in markup' => ['?>}<?php'];
    }

    #[DataProvider('punctuationInsideStringsAndMarkup')]
    public function testPunctuationInsideAStringOrMarkupLeavesTheNextMethodInItsClass(string $body): void
    {
        self::assertSame(
            [['kind' => 'class', 'name' => 'Cart', 'certain' => true], ['kind' => 'method', 'name' => 'Cart::first', 'certain' => true], ['kind' => 'method', 'name' => 'Cart::save', 'certain' => true]],
            $this->scanOf('<?php class Cart { public function first() { '.$body.' } public function save() {} }')->declarations(),
        );
    }

    public function testAPropertyHookAndAClosureConstantLeaveTheNextMethodInItsClass(): void
    {
        self::assertSame(
            [['kind' => 'class', 'name' => 'Cart', 'certain' => true], ['kind' => 'constant', 'name' => 'Cart::TOTAL', 'certain' => true], ['kind' => 'method', 'name' => 'Cart::save', 'certain' => true]],
            $this->scanOf('<?php class Cart { public string $label { get { return "cart"; } } const TOTAL = static function () { return 1; }; public function save() {} }')->declarations(),
        );
    }

    public function testAFunctionInAConstantClosureIsSeenAndUncertain(): void
    {
        self::assertSame(
            [['kind' => 'constant', 'name' => 'BOOT', 'certain' => true], ['kind' => 'function', 'name' => 'helper', 'certain' => false], ['kind' => 'class', 'name' => 'Cart', 'certain' => true]],
            $this->scanOf('<?php const BOOT = static function () { function helper() {} }; class Cart {}')->declarations(),
        );
    }

    public function testAFunctionInAnAttributeClosureIsSeenAndUncertainWhileTheClassAfterItStaysCertain(): void
    {
        self::assertSame(
            [['kind' => 'function', 'name' => 'helper', 'certain' => false], ['kind' => 'class', 'name' => 'Cart', 'certain' => true], ['kind' => 'method', 'name' => 'Cart::save', 'certain' => true]],
            $this->scanOf('<?php #[Hook(static function () { function helper() {} })] #[Entity] final class Cart { public function save() {} }')->declarations(),
        );
    }

    public function testAnImportBelowADeclarationGivesTheFileNoSingleScope(): void
    {
        self::assertFalse($this->scanOf('<?php namespace Shop; class Cart {} use Other\Money;')->hasOneScope());
    }

    public function testImportsBeforeTheDeclarationsGiveTheFileOneScope(): void
    {
        $scan = $this->scanOf('<?php namespace Shop; use Other\Money; use function Other\helper; class Cart {}');

        self::assertTrue($scan->hasOneScope());
        self::assertSame('Shop', $scan->namespace());
        self::assertSame('Other\helper', $scan->imports()->nameFor(PhpImports::FUNCTION_TYPE, 'helper'));
    }

    #[TestWith(['<?php namespace'])]
    #[TestWith(['<?php namespace Shop'])]
    public function testAFileCutOffAfterTheNamespaceKeywordEndsTheScanWithNoDeclaration(string $source): void
    {
        self::assertSame([], $this->scanOf($source)->declarations());
    }

    public function testADeclarationBeforeACutOffNamespaceKeywordIsStillSeen(): void
    {
        self::assertSame([['kind' => 'class', 'name' => 'Cart', 'certain' => true]], $this->scanOf('<?php class Cart {} namespace')->declarations());
    }

    private function scanOf(string $source): PhpLooseScan
    {
        return PhpLooseScan::of(PhpTokens::loose($source));
    }
}
