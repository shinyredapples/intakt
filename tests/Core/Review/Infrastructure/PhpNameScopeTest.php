<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\Infrastructure;

use Intakt\Core\Review\Domain\MissingNameClaim;
use Intakt\Core\Review\Infrastructure\PhpImports;
use Intakt\Core\Review\Infrastructure\PhpNameScope;
use Intakt\Core\Review\Infrastructure\SoughtName;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(PhpNameScope::class)]
#[UsesClass(PhpImports::class)]
#[UsesClass(SoughtName::class)]
#[UsesClass(MissingNameClaim::class)]
final class PhpNameScopeTest extends TestCase
{
    // One string per `use` statement, because PHP rejects a type word inside a plain list.
    private const array IMPORTS = ['Shop\Domain as D, Shop\Other\Cart as Basket, Shop\Money as Cash', 'function Lib\helper as run', 'const Lib\LIMIT as MAX'];

    /**
     * @return iterable<string, array{string, string, list<string>}>
     */
    public static function names(): iterable
    {
        yield 'an unimported class in the current namespace' => ['Cart', 'class', ['Shop\Cart']];
        yield 'an unimported qualified class below the current namespace' => ['Sub\Cart', 'class', ['Shop\Sub\Cart']];
        yield 'a fully qualified class past every import' => ['\Basket', 'class', ['Basket']];
        yield 'an imported alias' => ['Basket', 'class', ['Shop\Other\Cart']];
        yield 'an imported alias in another letter case with its suffix' => ['d\Cart', 'class', ['Shop\Domain\Cart']];
        yield 'the class of a member through an alias' => ['Cash::total', 'method', ['Shop\Money']];
        yield 'a namespace-relative name past an alias of the same name' => ['namespace\Basket', 'class', ['Shop\Basket']];
        yield 'a namespace-relative name in upper case' => ['NAMESPACE\Sub\Cart', 'class', ['Shop\Sub\Cart']];
        yield 'a namespace-relative function with no global fallback' => ['namespace\helper', 'function', ['Shop\helper']];
        yield 'a function in the current namespace or the global one' => ['slug', 'function', ['Shop\slug', 'slug']];
        yield 'an imported function alias in another letter case' => ['RUN', 'function', ['Lib\helper']];
        yield 'an imported constant alias' => ['MAX', 'constant', ['Lib\LIMIT']];
        yield 'a constant alias in another letter case, which PHP does not import' => ['max', 'constant', ['Shop\max', 'max']];
        yield 'a class alias is no function import' => ['Basket', 'function', ['Shop\Basket', 'Basket']];
        yield 'a qualified function through a class alias' => ['D\helper', 'function', ['Shop\Domain\helper']];
        yield 'a fully qualified function' => ['\Lib\helper', 'function', ['Lib\helper']];
    }

    /**
     * @param list<string> $qualified
     */
    #[DataProvider('names')]
    public function testANameResolvesAgainstTheNamespaceAndImportsOfItsFile(string $name, string $kind, array $qualified): void
    {
        self::assertSame($qualified, PhpNameScope::of('Shop', self::imports())->qualify($this->sought($name, $kind)));
    }

    public function testANameInTheGlobalNamespaceKeepsItsSpellingWithoutAFallback(): void
    {
        $scope = PhpNameScope::of('', PhpImports::none());

        self::assertSame(
            [['Cart'], ['helper'], ['Cart']],
            [$scope->qualify($this->sought('Cart', 'class')), $scope->qualify($this->sought('helper', 'function')), $scope->qualify($this->sought('namespace\Cart', 'class'))],
        );
    }

    public function testAnUnknownScopeResolvesOnlyAFullyQualifiedName(): void
    {
        $scope = PhpNameScope::unknown();

        self::assertSame(
            [['Shop\Cart'], null, null],
            [$scope->qualify($this->sought('\Shop\Cart', 'class')), $scope->qualify($this->sought('Cart', 'class')), $scope->qualify($this->sought('namespace\Cart', 'class'))],
        );
    }

    private function sought(string $name, string $kind): SoughtName
    {
        $sought = SoughtName::of(new MissingNameClaim($name, $kind));
        self::assertNotNull($sought);

        return $sought;
    }

    private static function imports(): PhpImports
    {
        return array_reduce(self::IMPORTS, static fn (PhpImports $imports, string $statement): PhpImports => $imports->with($statement), PhpImports::none());
    }
}
