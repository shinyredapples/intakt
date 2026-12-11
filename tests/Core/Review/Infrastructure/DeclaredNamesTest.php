<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\Infrastructure;

use Intakt\Core\Review\Contract\Checkout;
use Intakt\Core\Review\Domain\MissingNameClaim;
use Intakt\Core\Review\Infrastructure\CheckedOutFile;
use Intakt\Core\Review\Infrastructure\CheckoutFileNames;
use Intakt\Core\Review\Infrastructure\DeclaredNames;
use Intakt\Core\Review\Infrastructure\PhpDeclarations;
use Intakt\Core\Review\Infrastructure\PhpNameScope;
use Intakt\Core\Review\Infrastructure\SoughtName;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(DeclaredNames::class)]
#[CoversClass(PhpDeclarations::class)]
#[CoversClass(PhpNameScope::class)]
#[CoversClass(SoughtName::class)]
#[UsesClass(Checkout::class)]
#[UsesClass(CheckoutFileNames::class)]
#[UsesClass(CheckedOutFile::class)]
#[UsesClass(MissingNameClaim::class)]
final class DeclaredNamesTest extends TestCase
{
    private const string CART = <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace Shop\Cart;

        use Shop\Pricing\Discount;
        use function Shop\Pricing\roundDown;
        use const Shop\Pricing\LIMIT;

        // GhostInComment is not declared.
        final readonly class Cart
        {
            public const string CURRENCY = 'EUR', REGION = 'EU';

            public function total(): int
            {
                $label = 'GhostInString';
                $anonymous = new class {
                    public function hidden(): void
                    {
                    }
                };

                return new Discount()->of(roundDown(LIMIT), Cart::class, $label);
            }

            public function list(): array
            {
                switch ($this->total()) {
                    case SWITCHED:
                        return [];
                }

                return [];
            }
        }

        enum Status: string
        {
            case Open = 'open';
            case Closed = 'closed';
        }

        interface Priced
        {
            public function &priceOf(): int;
        }

        function helper(): void
        {
        }

        abstract class Base
        {
            abstract public function run(int $limit = 3): void;

            public function guarded(\Closure $check = static function (): bool { return true; }): void
            {
                $check();
            }
        }
        PHP;

    private const string CHECKOUT = <<<'PHP'
        <?php

        namespace Shop\Checkout;

        use Shop\Cart\Cart;
        use Shop\Cart\{Status, Priced as Pricing};
        use function Shop\Cart\Base as Bottom;

        final class Till
        {
            use \Shop\Cart\Base;
        }
        PHP;

    private const string FIXTURE = <<<'PHP'
        <?php

        namespace Tests\Fixtures;

        final class Cart
        {
            public function total(): int
            {
                return 0;
            }
        }
        PHP;

    private string $root;

    /**
     * @return iterable<string, array{string, ?string, int}>
     */
    public static function declaredNames(): iterable
    {
        yield 'a class the cited file imports' => ['Cart', 'src/Checkout.php', 12];
        yield 'a class under its alias in a group import' => ['Pricing', 'src/Checkout.php', 45];
        yield 'an alias in another letter case' => ['cart', 'src/Checkout.php', 12];
        yield 'a class in the cited file\'s own namespace' => ['Status', 'src/Cart.php', 39];
        yield 'a class by its qualified name without a cited file' => ['Shop\Cart\Cart', null, 12];
        yield 'a class by its fully qualified name' => ['\Shop\Cart\Cart', null, 12];
        yield 'a method of its class' => ['Cart::total', 'src/Checkout.php', 16];
        yield 'a method as a call' => ['Cart::total()', 'src/Checkout.php', 16];
        yield 'a method of its qualified class' => ['Shop\Cart\Cart::total()', null, 16];
        yield 'a method named by a keyword' => ['Cart::list', 'src/Cart.php', 28];
        yield 'a typed constant' => ['Cart::CURRENCY', 'src/Cart.php', 14];
        yield 'the second constant of one statement' => ['Cart::REGION', 'src/Cart.php', 14];
        yield 'an enum case' => ['Status::Closed', 'src/Cart.php', 42];
        yield 'a method whose default holds a closure' => ['Base::guarded', 'src/Cart.php', 58];
    }

    /**
     * @return iterable<string, array{string, ?string}>
     */
    public static function namesWithoutADeclaration(): iterable
    {
        yield 'a bare class without a cited file' => ['Cart', null];
        yield 'a bare class cited from a file that is not PHP' => ['Cart', 'README.md'];
        yield 'a bare class cited from a file the head lacks' => ['Cart', 'src/Gone.php'];
        yield 'a class the cited file imports from elsewhere' => ['Discount', 'src/Cart.php'];
        yield 'a trait use inside a class, which imports nothing' => ['Base', 'src/Checkout.php'];
        yield 'a function import, which imports no class' => ['Bottom::guarded', 'src/Checkout.php'];
        yield 'a function by its qualified name' => ['Shop\Cart\helper', null];
        yield 'a bare function call' => ['helper()', 'src/Cart.php'];
        yield 'a method by its plain name' => ['total', 'src/Cart.php'];
        yield 'an interface method without a body' => ['Priced::priceOf', 'src/Cart.php'];
        yield 'an abstract method' => ['Base::run', 'src/Cart.php'];
        yield 'a constant claimed as a call' => ['Cart::CURRENCY()', 'src/Cart.php'];
        yield 'a method under another class' => ['Status::total', 'src/Cart.php'];
        yield 'a method of an anonymous class under the enclosing class' => ['Cart::hidden', 'src/Cart.php'];
        yield 'a switch case' => ['Cart::SWITCHED', 'src/Cart.php'];
        yield 'a name in a comment' => ['GhostInComment', 'src/Cart.php'];
        yield 'a name in a string' => ['GhostInString', 'src/Cart.php'];
        yield 'a class under another namespace' => ['Shop\Pricing\Cart', null];
        yield 'a sentence' => ['the Cart class', 'src/Cart.php'];
        yield 'a variable' => ['$label', 'src/Cart.php'];
        yield 'a path' => ['src/Cart.php', 'src/Cart.php'];
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function declarationsThatMayNotRun(): iterable
    {
        yield 'a class inside a branch' => ["<?php\nnamespace App;\nif (!class_exists(Foo::class)) {\n    final class Foo\n    {\n        public function run(): int\n        {\n            return 1;\n        }\n    }\n}\n", 'App\Foo'];
        yield 'a method of a class inside a branch' => ["<?php\nnamespace App;\nif (!class_exists(Foo::class)) {\n    final class Foo\n    {\n        public function run(): int\n        {\n            return 1;\n        }\n    }\n}\n", 'App\Foo::run'];
        yield 'a class inside a function' => ["<?php\nnamespace App;\nfunction make(): void\n{\n    final class Foo {}\n}\n", 'App\Foo'];
        yield 'a class in a braced namespace inside a branch' => ["<?php\nnamespace App {\n    if (false) {\n        final class Foo {}\n    }\n}\n", 'App\Foo'];
        yield 'a class below a return' => ["<?php\nnamespace App;\nreturn;\nfinal class Foo {}\n", 'App\Foo'];
        yield 'a class below a throw' => ["<?php\nnamespace App;\nthrow new \\LogicException('gone');\nfinal class Foo {}\n", 'App\Foo'];
        yield 'a class in a colon block' => ["<?php\nnamespace App;\nif (PHP_VERSION_ID > 0):\n    final class Foo {}\nendif;\n", 'App\Foo'];
        yield 'a class skipped by a top-level goto' => ["<?php\nnamespace App;\ngoto done;\nfinal class Foo {}\ndone:\necho 1;\n", 'App\Foo'];
        yield 'a class skipped by a goto in a branch' => ["<?php\nnamespace App;\nif (PHP_VERSION_ID > 0) {\n    goto done;\n}\nfinal class Foo {}\ndone:\necho 1;\n", 'App\Foo'];
        yield 'a method of a class skipped by a goto' => ["<?php\nnamespace App;\ngoto done;\nfinal class Foo\n{\n    public function run(): int\n    {\n        return 1;\n    }\n}\ndone:\necho 1;\n", 'App\Foo::run'];
        yield 'a function declared inside a method' => ["<?php\nnamespace App;\nfinal class Foo\n{\n    public function run(): void\n    {\n        function inner(): int\n        {\n            return 1;\n        }\n    }\n}\n", 'App\Foo::inner'];
        yield 'a method whose body only throws' => ["<?php\nnamespace App;\nfinal class Foo\n{\n    public function run(): int\n    {\n        throw new \\LogicException('Not implemented');\n    }\n}\n", 'App\Foo::run()'];
        yield 'a method with an empty body' => ["<?php\nnamespace App;\nfinal class Foo\n{\n    public function run(): void\n    {\n    }\n}\n", 'App\Foo::run'];
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function declarationsThatAlwaysRun(): iterable
    {
        yield 'a class in a braced namespace' => ["<?php\nnamespace App {\n    final class Foo {}\n}\n", 'App\Foo', 'src/Foo.php:3'];
        yield 'a final readonly class below a class constant reference' => ["<?php\nnamespace App;\n\$name = Bar::class;\nfinal readonly class Foo {}\n", 'App\Foo', 'src/Foo.php:4'];
        yield 'a class below a closure that returns' => ["<?php\nnamespace App;\n\$check = static function (): int {\n    return 1;\n};\nfinal class Foo {}\n", 'App\Foo', 'src/Foo.php:6'];
        yield 'a class beside the word goto in a string and a comment' => ["<?php\nnamespace App;\n// goto done;\n\$jump = 'goto done;';\nfinal class Foo {}\n", 'App\Foo', 'src/Foo.php:5'];
        yield 'a method that throws only after its work' => ["<?php\nnamespace App;\nfinal class Foo\n{\n    public function run(): never\n    {\n        \$this->log();\n        throw new \\LogicException('stop');\n    }\n}\n", 'App\Foo::run', 'src/Foo.php:5'];
    }

    #[DataProvider('declarationsThatMayNotRun')]
    public function testADeclarationThatMayNotRunOrDoesNothingLeavesTheClaimUnrefuted(string $code, string $name): void
    {
        $this->checkOut('src/Foo.php', $code);

        self::assertNull($this->declarationOf($name, null));
    }

    #[DataProvider('declarationsThatAlwaysRun')]
    public function testADeclarationThatAlwaysRunsRefutesTheClaim(string $code, string $name, string $at): void
    {
        $this->checkOut('src/Foo.php', $code);

        self::assertSame($at, $this->declarationOf($name, null));
    }

    public function testAConditionalDeclarationBesideAnotherLeavesTheClaimUnrefuted(): void
    {
        $this->checkOut('src/Foo.php', "<?php\nnamespace App;\nfinal class Foo {}\n");
        $this->checkOut('src/Polyfill.php', "<?php\nnamespace App;\nif (!class_exists(Foo::class)) {\n    final class Foo {}\n}\n");

        self::assertNull($this->declarationOf('App\Foo', null));
    }

    #[DataProvider('declaredNames')]
    public function testADeclarationOfTheResolvedNameIsFoundWithItsPathAndLine(string $name, ?string $citedFile, int $line): void
    {
        $this->checkOut('src/Cart.php', self::CART);
        $this->checkOut('src/Checkout.php', self::CHECKOUT);

        self::assertSame('src/Cart.php:'.$line, $this->declarationOf($name, $citedFile));
    }

    #[DataProvider('namesWithoutADeclaration')]
    public function testANameTheCheckoutOnlyReferencesNeverDeclaresOrCannotResolveHasNoDeclaration(string $name, ?string $citedFile): void
    {
        $this->checkOut('src/Cart.php', self::CART);
        $this->checkOut('src/Checkout.php', self::CHECKOUT);
        $this->checkOut('README.md', self::CART);

        self::assertNull($this->declarationOf($name, $citedFile));
    }

    public function testAFixtureDeclaringTheSameShortNameInAnotherNamespaceDoesNotRefuteADeletedClass(): void
    {
        $this->checkOut('src/Checkout.php', self::CHECKOUT);
        $this->checkOut('tests/Fixtures/Cart.php', self::FIXTURE);

        self::assertNull($this->declarationOf('Cart', 'src/Checkout.php'));
        self::assertNull($this->declarationOf('Cart::total', 'src/Checkout.php'));
    }

    public function testTwoDeclarationsOfTheResolvedNameLeaveTheClaimUnrefuted(): void
    {
        $this->checkOut('src/Cart.php', self::CART);
        $this->checkOut('tests/Fixtures/Cart.php', self::CART);

        self::assertNull($this->declarationOf('Shop\Cart\Cart', null));
    }

    public function testABareNameCitedFromAFileWithTwoNamespacesIsNotResolved(): void
    {
        $this->checkOut('src/Cart.php', self::CART);
        $this->checkOut('src/Two.php', "<?php\nnamespace Shop\\Cart;\nfinal class One {}\nnamespace Shop\\Other;\nfinal class Two {}\n");

        self::assertNull($this->declarationOf('Cart', 'src/Two.php'));
    }

    public function testABareNameCitedFromABracedNamespaceResolvesThroughItsImports(): void
    {
        $this->checkOut('src/Cart.php', self::CART);
        $this->checkOut('src/Braced.php', "<?php\nnamespace Shop\\Other {\n    use Shop\\Cart\\Cart as Basket;\n    final class Holder {}\n}\n");

        self::assertSame('src/Cart.php:12', $this->declarationOf('Basket', 'src/Braced.php'));
    }

    /**
     * @return iterable<string, array{string, MissingNameClaim}>
     */
    public static function declarationsOfAnotherKind(): iterable
    {
        yield 'an interface for a missing class' => ["<?php\nnamespace App;\ninterface Foo {}\n", new MissingNameClaim('App\Foo', 'class')];
        yield 'a class for a missing enum' => ["<?php\nnamespace App;\nfinal class Foo {}\n", new MissingNameClaim('App\Foo', 'enum')];
        yield 'a constant for a missing method' => ["<?php\nnamespace App;\nfinal class Foo\n{\n    public const total = 0;\n}\n", new MissingNameClaim('App\Foo::total', 'method')];
        yield 'a method for a missing constant' => ["<?php\nnamespace App;\nfinal class Foo\n{\n    public function total(): int\n    {\n        return 1;\n    }\n}\n", new MissingNameClaim('App\Foo::total', 'constant')];
        yield 'a class for a missing method' => ["<?php\nnamespace App;\nfinal class Foo {}\n", new MissingNameClaim('App\Foo', 'method')];
        yield 'a method for a missing class' => ["<?php\nnamespace App;\nfinal class Foo\n{\n    public function total(): int\n    {\n        return 1;\n    }\n}\n", new MissingNameClaim('App\Foo::total', 'class')];
        yield 'a class for a missing property' => ["<?php\nnamespace App;\nfinal class Foo\n{\n    public int \$total = 0;\n}\n", new MissingNameClaim('App\Foo::total', 'property')];
    }

    #[DataProvider('declarationsOfAnotherKind')]
    public function testADeclarationOfAnotherKindThanTheClaimNamesLeavesItUnrefuted(string $code, MissingNameClaim $claim): void
    {
        $this->checkOut('src/Foo.php', $code);

        self::assertNull($this->declarationClaimed($claim));
    }

    /**
     * @return iterable<string, array{string, MissingNameClaim, string}>
     */
    public static function declarationsOfTheClaimedKind(): iterable
    {
        yield 'an interface' => ["<?php\nnamespace App;\ninterface Foo {}\n", new MissingNameClaim('App\Foo', 'interface'), 'src/Foo.php:3'];
        yield 'an interface as a type' => ["<?php\nnamespace App;\ninterface Foo {}\n", new MissingNameClaim('App\Foo', 'type'), 'src/Foo.php:3'];
        yield 'an enum' => ["<?php\nnamespace App;\nenum Foo {}\n", new MissingNameClaim('App\Foo', 'enum'), 'src/Foo.php:3'];
        yield 'a constant' => ["<?php\nnamespace App;\nfinal class Foo\n{\n    public const total = 0;\n}\n", new MissingNameClaim('App\Foo::total', 'constant'), 'src/Foo.php:5'];
        yield 'a method by the word function' => ["<?php\nnamespace App;\nfinal class Foo\n{\n    public function total(): int\n    {\n        return 1;\n    }\n}\n", new MissingNameClaim('App\Foo::total', 'function'), 'src/Foo.php:5'];
        yield 'an enum case' => ["<?php\nnamespace App;\nenum Foo\n{\n    case Open;\n}\n", new MissingNameClaim('App\Foo::Open', 'case'), 'src/Foo.php:5'];
    }

    #[DataProvider('declarationsOfTheClaimedKind')]
    public function testADeclarationOfTheKindTheClaimNamesRefutesIt(string $code, MissingNameClaim $claim, string $at): void
    {
        $this->checkOut('src/Foo.php', $code);

        self::assertSame($at, $this->declarationClaimed($claim));
    }

    public function testAnImportBelowOtherCodeLeavesABareNameOfTheCitedFileUnresolved(): void
    {
        $this->checkOut('src/Call.php', "<?php\nnamespace Shop;\n\$atCitation = Thing::class;\nuse Support\\Thing;\n");
        $this->checkOut('src/Thing.php', "<?php\nnamespace Support;\nfinal class Thing {}\n");

        self::assertNull($this->declarationOf('Thing', 'src/Call.php'));
    }

    public function testAClosureCapturingAVariableBelowTheImportsLeavesThemResolvingABareName(): void
    {
        $this->checkOut('src/Call.php', "<?php\nnamespace Shop;\nuse Support\\Thing;\n\$size = 1;\n\$sized = static function () use (\$size): int {\n    return \$size;\n};\n");
        $this->checkOut('src/Thing.php', "<?php\nnamespace Support;\nfinal class Thing {}\n");

        self::assertSame('src/Thing.php:3', $this->declarationOf('Thing', 'src/Call.php'));
    }

    public function testADeclarationInAFileThatIsNotPhpIsNotFound(): void
    {
        $this->checkOut('src/Cart.txt', self::CART);

        self::assertNull($this->declarationOf('Shop\Cart\Cart', null));
    }

    public function testADeclarationInAFileThatDoesNotParseIsNotFound(): void
    {
        $this->checkOut('src/Cart.php', self::CART."\n/* unterminated");

        self::assertNull($this->declarationOf('Shop\Cart\Cart', null));
    }

    public function testABareNameCitedFromAFileThatDoesNotParseIsNotResolved(): void
    {
        $this->checkOut('src/Cart.php', self::CART);
        $this->checkOut('src/Broken.php', self::CHECKOUT."\n/* unterminated");

        self::assertNull($this->declarationOf('Cart', 'src/Broken.php'));
    }

    public function testADeclarationInTheGitDirectoryIsNotFound(): void
    {
        $this->checkOut('.git/Cart.php', self::CART);

        self::assertNull($this->declarationOf('Shop\Cart\Cart', null));
    }

    public function testADeclarationBehindASymbolicLinkIsNotFound(): void
    {
        $outside = $this->root.'-outside';
        new Filesystem()->dumpFile($outside.'/Cart.php', self::CART);
        new Filesystem()->mkdir($this->root);
        symlink($outside.'/Cart.php', $this->root.'/Cart.php');

        try {
            self::assertNull($this->declarationOf('Shop\Cart\Cart', null));
        } finally {
            new Filesystem()->remove($outside);
        }
    }

    public function testACheckoutThatIsGoneHasNoDeclaration(): void
    {
        self::assertNull(new DeclaredNames(new PhpDeclarations())->declarationOf($this->root.'-gone', new MissingNameClaim('Shop\Cart\Cart', ''), null));
    }

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/intakt-declared-names-'.bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->root);
    }

    private function checkOut(string $path, string $code): void
    {
        new Filesystem()->dumpFile($this->root.'/'.$path, $code);
    }

    private function declarationOf(string $name, ?string $citedFile): ?string
    {
        return new DeclaredNames(new PhpDeclarations())->declarationOf($this->root, new MissingNameClaim($name, ''), $citedFile);
    }

    private function declarationClaimed(MissingNameClaim $claim): ?string
    {
        return new DeclaredNames(new PhpDeclarations())->declarationOf($this->root, $claim, null);
    }
}
