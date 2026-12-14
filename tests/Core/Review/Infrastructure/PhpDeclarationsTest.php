<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\Infrastructure;

use Intakt\Core\Review\Domain\MissingNameClaim;
use Intakt\Core\Review\Infrastructure\PhpBlocks;
use Intakt\Core\Review\Infrastructure\PhpDeclarations;
use Intakt\Core\Review\Infrastructure\PhpImports;
use Intakt\Core\Review\Infrastructure\PhpLooseScan;
use Intakt\Core\Review\Infrastructure\PhpNameScope;
use Intakt\Core\Review\Infrastructure\PhpTokens;
use Intakt\Core\Review\Infrastructure\SoughtName;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(PhpDeclarations::class)]
#[UsesClass(PhpTokens::class)]
#[UsesClass(PhpBlocks::class)]
#[UsesClass(PhpLooseScan::class)]
#[UsesClass(PhpImports::class)]
#[UsesClass(PhpNameScope::class)]
#[UsesClass(SoughtName::class)]
#[UsesClass(MissingNameClaim::class)]
final class PhpDeclarationsTest extends TestCase
{
    private const string EVERY_KIND = <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace Shop;

        use Other\Money;

        interface Priced { public function price(): Money; }
        trait Totals { abstract public function total(): int; }
        enum Status: string { case Open = 'open'; const DEFAULT = self::Open; }
        #[Entity(class: Product::class)]
        final readonly class Cart implements Priced { use Totals; public const string KIND = 'cart'; public function price(): Money { return new Money(); } public function list(): array { return []; } }
        function helper(): void {}
        const LIMIT = 10, NAMES = ['a', 'b'];
        PHP;

    /**
     * @return iterable<string, array{string}>
     */
    public static function codeBeforeTheDeclaration(): iterable
    {
        yield 'a top-level return' => ['<?php return; class Cart {}'];
        yield 'an exit' => ['<?php exit; class Cart {}'];
        yield 'a goto' => ['<?php goto end; class Cart {} end:'];
        yield 'a label' => ['<?php start: class Cart {}'];
        yield 'an if block with a return inside it' => ['<?php if (PHP_VERSION_ID > 0) { return; } class Cart {}'];
        yield 'an if in alternative syntax around it' => ['<?php if (PHP_VERSION_ID > 0): class Cart {} endif;'];
        yield 'an expression' => ['<?php $loaded = true; class Cart {}'];
        yield 'a call with a named argument spelled class' => ['<?php foo(class: 1); class Cart {}'];
        yield 'a declare block' => ['<?php declare(ticks=1) { } class Cart {}'];
        yield 'markup before the code' => ["<html>\n<?php class Cart {}"];
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function declarationsInsideABlock(): iterable
    {
        yield 'a class in an if block' => ['<?php if (!class_exists(Cart::class)) { class Cart {} }', 'Cart'];
        yield 'a class in a bare block' => ['<?php { class Cart {} }', 'Cart'];
        yield 'a class in a function body' => ['<?php function boot() { class Cart {} }', 'Cart'];
        yield 'a function in a method body' => ['<?php class Boot { public function run() { function helper() {} } }', 'helper'];
        yield 'a class in a closure' => ['<?php $boot = function () { class Cart {} };', 'Cart'];
        yield 'a function in a constant closure' => ['<?php const BOOT = static function () { function helper() {} };', 'helper'];
        yield 'a function in a class constant closure' => ['<?php class Boot { const RUN = static function () { function helper() {} }; }', 'helper'];
    }

    public function testEachDeclarationIsRecordedWithItsOwnKindAndQualifiedName(): void
    {
        self::assertSame([
            ['kind' => 'interface', 'name' => 'Shop\Priced', 'certain' => true],
            ['kind' => 'method', 'name' => 'Shop\Priced::price', 'certain' => true],
            ['kind' => 'trait', 'name' => 'Shop\Totals', 'certain' => true],
            ['kind' => 'method', 'name' => 'Shop\Totals::total', 'certain' => true],
            ['kind' => 'enum', 'name' => 'Shop\Status', 'certain' => true],
            ['kind' => 'constant', 'name' => 'Shop\Status::DEFAULT', 'certain' => true],
            ['kind' => 'class', 'name' => 'Shop\Cart', 'certain' => true],
            ['kind' => 'constant', 'name' => 'Shop\Cart::KIND', 'certain' => true],
            ['kind' => 'method', 'name' => 'Shop\Cart::price', 'certain' => true],
            ['kind' => 'method', 'name' => 'Shop\Cart::list', 'certain' => true],
            ['kind' => 'function', 'name' => 'Shop\helper', 'certain' => true],
            ['kind' => 'constant', 'name' => 'Shop\LIMIT', 'certain' => true],
            ['kind' => 'constant', 'name' => 'Shop\NAMES', 'certain' => true],
        ], PhpDeclarations::in(self::EVERY_KIND)->all());
    }

    #[DataProvider('codeBeforeTheDeclaration')]
    public function testADeclarationAfterOtherTopLevelCodeIsUncertain(string $source): void
    {
        self::assertSame([['kind' => 'class', 'name' => 'Cart', 'certain' => false]], PhpDeclarations::in($source)->all());
    }

    #[DataProvider('declarationsInsideABlock')]
    public function testADeclarationInsideABlockIsUncertain(string $source, string $name): void
    {
        self::assertFalse($this->certaintyOf(PhpDeclarations::in($source), $name));
    }

    public function testTheSameClassWithNothingBeforeItIsCertain(): void
    {
        self::assertSame([['kind' => 'class', 'name' => 'Cart', 'certain' => true]], PhpDeclarations::in('<?php class Cart {}')->all());
    }

    public function testAFileThatDoesNotParseHasNoCertainDeclarationAndNoKnownScope(): void
    {
        $declarations = PhpDeclarations::in('<?php namespace Shop; class Cart { public function save() {} ');

        self::assertSame([['kind' => 'class', 'name' => 'Shop\Cart', 'certain' => false], ['kind' => 'method', 'name' => 'Shop\Cart::save', 'certain' => false]], $declarations->all());
        self::assertNull($declarations->scope()->qualify($this->sought('Cart')));
    }

    public function testADeclarationInAFileWithADuplicateModifierIsUncertain(): void
    {
        self::assertSame(
            [['kind' => 'class', 'name' => 'Shop\Cart', 'certain' => false], ['kind' => 'method', 'name' => 'Shop\Cart::save', 'certain' => false]],
            PhpDeclarations::in('<?php namespace Shop; final final class Cart { public function save() {} }')->all(),
        );
    }

    public function testAFileCutOffAfterTheNamespaceKeywordLeavesItsClassUncertain(): void
    {
        self::assertSame([['kind' => 'class', 'name' => 'Cart', 'certain' => false]], PhpDeclarations::in('<?php class Cart {} namespace')->all());
    }

    public function testTwoDeclarationsOfOneClassLikeNameAreBothUncertain(): void
    {
        self::assertSame(
            [['kind' => 'class', 'name' => 'Cart', 'certain' => false], ['kind' => 'interface', 'name' => 'cart', 'certain' => false], ['kind' => 'function', 'name' => 'cart', 'certain' => true]],
            PhpDeclarations::in('<?php class Cart {} interface cart {} function cart() {}')->all(),
        );
    }

    public function testAFunctionAlsoDeclaredInAConstantClosureIsUncertain(): void
    {
        self::assertSame(
            [['kind' => 'constant', 'name' => 'BOOT', 'certain' => true], ['kind' => 'function', 'name' => 'helper', 'certain' => false], ['kind' => 'function', 'name' => 'helper', 'certain' => false]],
            PhpDeclarations::in('<?php const BOOT = static function () { function helper() {} }; function helper() {}')->all(),
        );
    }

    public function testAFunctionAlsoDeclaredInAnAttributeClosureIsUncertain(): void
    {
        self::assertSame(
            [['kind' => 'function', 'name' => 'helper', 'certain' => false], ['kind' => 'class', 'name' => 'Cart', 'certain' => true], ['kind' => 'function', 'name' => 'helper', 'certain' => false]],
            PhpDeclarations::in('<?php #[Hook(static function () { function helper() {} })] class Cart {} function helper() {}')->all(),
        );
    }

    public function testTheMembersOfAClassLikeDeclaredTwiceAreUncertainToo(): void
    {
        self::assertSame(
            [
                ['kind' => 'class', 'name' => 'Cart', 'certain' => false],
                ['kind' => 'method', 'name' => 'Cart::save', 'certain' => false],
                ['kind' => 'constant', 'name' => 'Cart::KIND', 'certain' => false],
                ['kind' => 'class', 'name' => 'cart', 'certain' => false],
                ['kind' => 'method', 'name' => 'cart::load', 'certain' => false],
                ['kind' => 'class', 'name' => 'Order', 'certain' => true],
                ['kind' => 'method', 'name' => 'Order::save', 'certain' => true],
            ],
            PhpDeclarations::in('<?php class Cart { function save() {} const KIND = 1; } class cart { function load() {} } class Order { function save() {} }')->all(),
        );
    }

    public function testTheFileScopeQualifiesAnImportedAlias(): void
    {
        $scope = PhpDeclarations::in('<?php namespace Shop; use Shop\Other\Cart as Basket; final class Order {}')->scope();

        self::assertSame(['Shop\Other\Cart'], $scope->qualify($this->sought('Basket')));
    }

    public function testAnImportBelowOtherCodeLeavesTheFileScopeUnknown(): void
    {
        $scope = PhpDeclarations::in('<?php namespace Shop; final class Order {} use Shop\Other\Cart as Basket;')->scope();

        self::assertNull($scope->qualify($this->sought('Basket')));
    }

    public function testASecondNamespaceLeavesTheFileScopeUnknown(): void
    {
        $scope = PhpDeclarations::in('<?php namespace Shop { final class Order {} } namespace Admin { final class Report {} }')->scope();

        self::assertNull($scope->qualify($this->sought('Order')));
    }

    private function certaintyOf(PhpDeclarations $declarations, string $name): ?bool
    {
        return array_find($declarations->all(), static fn (array $declaration): bool => $name === $declaration['name'])['certain'] ?? null;
    }

    private function sought(string $name): SoughtName
    {
        $sought = SoughtName::of(new MissingNameClaim($name, 'class'));
        self::assertNotNull($sought);

        return $sought;
    }
}
