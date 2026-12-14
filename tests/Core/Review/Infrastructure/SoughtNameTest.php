<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\Infrastructure;

use Intakt\Core\Review\Domain\MissingNameClaim;
use Intakt\Core\Review\Infrastructure\SoughtName;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(SoughtName::class)]
#[UsesClass(MissingNameClaim::class)]
final class SoughtNameTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string, array{string, ?string, bool}}>
     */
    public static function phpNames(): iterable
    {
        yield 'a qualified class' => ['Shop\Cart\Cart', 'class', ['Shop\Cart\Cart', null, false]];
        yield 'a fully qualified class' => ['\Shop\Cart\Cart', 'type', ['\Shop\Cart\Cart', null, false]];
        yield 'an interface' => ['Priced', 'interface', ['Priced', null, false]];
        yield 'a member call' => ['Cart::total()', 'method', ['Cart', 'total', true]];
        yield 'a member call of a qualified class' => ['\Shop\Cart\Cart::total()', '', ['\Shop\Cart\Cart', 'total', true]];
        yield 'a constant' => ['Cart::CURRENCY', 'constant', ['Cart', 'CURRENCY', false]];
        yield 'a standalone function' => ['Shop\helper', 'function', ['Shop\helper', null, false]];
        yield 'a standalone function call' => ['helper()', 'function', ['helper', null, true]];
        yield 'a standalone constant' => ['DEBUG', 'constant', ['DEBUG', null, false]];
        yield 'surrounding spaces' => [' Cart::total ', 'function', ['Cart', 'total', false]];
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function targetsThatNameNoDeclaration(): iterable
    {
        yield 'a sentence' => ['the Cart class', ''];
        yield 'a variable' => ['$label', ''];
        yield 'a path' => ['src/Cart.php', ''];
        yield 'a standalone call' => ['helper()', ''];
        yield 'a member without its class' => ['::total', ''];
        yield 'a trailing separator' => ['Shop\Cart\\', ''];
        yield 'a member with no kind word and no call marker' => ['Cart::STATUS', ''];
        yield 'a class-like kind on a member' => ['Cart::save', 'class'];
        yield 'any type on a member' => ['Cart::save', 'type'];
        yield 'a member kind on a class' => ['Cart', 'method'];
        yield 'a constant called like a method' => ['Cart::CURRENCY()', 'constant'];
        yield 'a bare name with no kind word' => ['Cart', ''];
        yield 'an enum case word, which no claim carries' => ['Status::Closed', 'case'];
        yield 'a standalone constant called like a function' => ['DEBUG()', 'constant'];
        yield 'a standalone call marked as a method' => ['helper()', 'method'];
        yield 'a kind no declaration proves' => ['Cart::items', 'property'];
        yield 'a member of the parent class' => ['parent::__construct()', ''];
        yield 'a member of the class itself' => ['self::total()', 'method'];
        yield 'a member of the late static class' => ['Static::create()', ''];
        yield 'a member of the class itself after a leading separator' => ['\\self::save()', 'method'];
        yield 'a member of the parent class after a leading separator' => ['\\Parent::save()', ''];
        yield 'a member of the late static class after a leading separator' => ['\\STATIC::save()', ''];
    }

    /**
     * @param array{string, ?string, bool} $shape
     */
    #[DataProvider('phpNames')]
    public function testAPhpNameKeepsItsSpellingMemberAndCallMarker(string $name, string $kind, array $shape): void
    {
        $sought = SoughtName::of(new MissingNameClaim($name, $kind));

        self::assertNotNull($sought);
        self::assertSame([...$shape, $kind], [$sought->classLike, $sought->member, $sought->call, $sought->kind]);
    }

    public function testOnlyAFunctionOrConstantWithoutAClassIsStandalone(): void
    {
        $standalone = static fn (string $name, string $kind): bool => SoughtName::of(new MissingNameClaim($name, $kind))?->isStandalone() ?? false;

        self::assertSame(
            [true, true, false, false],
            [$standalone('helper()', 'function'), $standalone('DEBUG', 'constant'), $standalone('Cart::total', 'function'), $standalone('Cart', 'class')],
        );
    }

    #[DataProvider('targetsThatNameNoDeclaration')]
    public function testATargetThatIsNoPhpNameOfItsKindYieldsNoSoughtName(string $name, string $kind): void
    {
        self::assertNull(SoughtName::of(new MissingNameClaim($name, $kind)));
    }
}
