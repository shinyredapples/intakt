<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\Infrastructure;

use Intakt\Core\Review\Contract\Checkout;
use Intakt\Core\Review\Infrastructure\CheckedOutFile;
use Intakt\Core\Review\Infrastructure\CheckoutFileNames;
use Intakt\Core\Review\Infrastructure\DeclaredNames;
use Intakt\Core\Review\Infrastructure\PhpDeclarations;
use Intakt\Core\Review\Infrastructure\SoughtName;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(DeclaredNames::class)]
#[CoversClass(PhpDeclarations::class)]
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
        PHP;

    private string $root;

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function declaredNames(): iterable
    {
        yield 'a class by its short name' => ['Cart', 12];
        yield 'a class by its qualified name' => ['Shop\Cart\Cart', 12];
        yield 'a class by its fully qualified name' => ['\Shop\Cart\Cart', 12];
        yield 'a method by its plain name' => ['total', 16];
        yield 'a method as a call' => ['total()', 16];
        yield 'a method of its class' => ['Cart::total', 16];
        yield 'a method of its qualified class' => ['Shop\Cart\Cart::total()', 16];
        yield 'a method named by a keyword' => ['Cart::list', 28];
        yield 'a typed constant' => ['Cart::CURRENCY', 14];
        yield 'the second constant of one statement' => ['Cart::REGION', 14];
        yield 'an enum' => ['Status', 39];
        yield 'an enum case' => ['Status::Closed', 42];
        yield 'an interface' => ['Priced', 45];
        yield 'a method returning a reference' => ['Priced::priceOf', 47];
        yield 'a function' => ['Shop\Cart\helper', 50];
        yield 'a method of an anonymous class by its plain name' => ['hidden', 20];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function namesWithoutADeclaration(): iterable
    {
        yield 'an imported class' => ['Discount'];
        yield 'an imported function' => ['roundDown'];
        yield 'an imported constant' => ['LIMIT'];
        yield 'a name in a comment' => ['GhostInComment'];
        yield 'a name in a string' => ['GhostInString'];
        yield 'a switch case' => ['SWITCHED'];
        yield 'a method under another class' => ['Status::total'];
        yield 'a class under another namespace' => ['Shop\Pricing\Cart'];
        yield 'a method of an anonymous class under the enclosing class' => ['Cart::hidden'];
        yield 'a method as a qualified top-level name' => ['Shop\Cart\total'];
        yield 'a name of another letter case' => ['cart'];
        yield 'a sentence' => ['the Cart class'];
        yield 'a variable' => ['$label'];
        yield 'a path' => ['src/Cart.php'];
    }

    #[DataProvider('declaredNames')]
    public function testADeclarationInTheCheckoutIsFoundWithItsPathAndLine(string $name, int $line): void
    {
        $this->checkOut('src/Cart.php', self::CART);

        self::assertSame('src/Cart.php:'.$line, new DeclaredNames(new PhpDeclarations())->declarationOf($this->root, $name));
    }

    #[DataProvider('namesWithoutADeclaration')]
    public function testANameTheCheckoutOnlyReferencesOrNeverDeclaresHasNoDeclaration(string $name): void
    {
        $this->checkOut('src/Cart.php', self::CART);

        self::assertNull(new DeclaredNames(new PhpDeclarations())->declarationOf($this->root, $name));
    }

    public function testTheFirstDeclarationInPathOrderIsNamed(): void
    {
        $this->checkOut('src/b/Cart.php', self::CART);
        $this->checkOut('src/a/Cart.php', self::CART);

        self::assertSame('src/a/Cart.php:12', new DeclaredNames(new PhpDeclarations())->declarationOf($this->root, 'Cart'));
    }

    public function testADeclarationInAFileThatIsNotPhpIsNotFound(): void
    {
        $this->checkOut('src/Cart.txt', self::CART);

        self::assertNull(new DeclaredNames(new PhpDeclarations())->declarationOf($this->root, 'Cart'));
    }

    public function testADeclarationInAFileThatDoesNotParseIsNotFound(): void
    {
        $this->checkOut('src/Cart.php', self::CART."\n/* unterminated");

        self::assertNull(new DeclaredNames(new PhpDeclarations())->declarationOf($this->root, 'Cart'));
    }

    public function testADeclarationInTheGitDirectoryIsNotFound(): void
    {
        $this->checkOut('.git/Cart.php', self::CART);

        self::assertNull(new DeclaredNames(new PhpDeclarations())->declarationOf($this->root, 'Cart'));
    }

    public function testADeclarationBehindASymbolicLinkIsNotFound(): void
    {
        $outside = $this->root.'-outside';
        new Filesystem()->dumpFile($outside.'/Cart.php', self::CART);
        new Filesystem()->mkdir($this->root);
        symlink($outside.'/Cart.php', $this->root.'/Cart.php');

        try {
            self::assertNull(new DeclaredNames(new PhpDeclarations())->declarationOf($this->root, 'Cart'));
        } finally {
            new Filesystem()->remove($outside);
        }
    }

    public function testACheckoutThatIsGoneHasNoDeclaration(): void
    {
        self::assertNull(new DeclaredNames(new PhpDeclarations())->declarationOf($this->root.'-gone', 'Cart'));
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
}
