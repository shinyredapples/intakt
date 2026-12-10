<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\Infrastructure;

use Intakt\Core\Review\Contract\Checkout;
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
        self::assertNull(new DeclaredNames(new PhpDeclarations())->declarationOf($this->root.'-gone', 'Shop\Cart\Cart', null));
    }

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/intakt-declared-names-'.bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->root);
    }

    private function declarationOf(string $name, ?string $citedFile): ?string
    {
        return new DeclaredNames(new PhpDeclarations())->declarationOf($this->root, $name, $citedFile);
    }

    private function checkOut(string $path, string $code): void
    {
        new Filesystem()->dumpFile($this->root.'/'.$path, $code);
    }
}
