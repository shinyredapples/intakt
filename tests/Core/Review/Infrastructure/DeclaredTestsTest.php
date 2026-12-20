<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\Infrastructure;

use Intakt\Core\Review\Contract\Checkout;
use Intakt\Core\Review\Domain\ClaimedTestKind;
use Intakt\Core\Review\Infrastructure\CheckedOutFile;
use Intakt\Core\Review\Infrastructure\CheckoutFileNames;
use Intakt\Core\Review\Infrastructure\DeclarationSearch;
use Intakt\Core\Review\Infrastructure\DeclaredNames;
use Intakt\Core\Review\Infrastructure\DeclaredTests;
use Intakt\Core\Review\Infrastructure\PhpDeclarations;
use Intakt\Core\Review\Infrastructure\PhpLooseScan;
use Intakt\Core\Review\Infrastructure\PhpNameScope;
use Intakt\Core\Review\Infrastructure\PhpTokens;
use Intakt\Core\Review\Infrastructure\TestCaseParents;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(DeclaredTests::class)]
#[CoversClass(CheckedOutFile::class)]
#[CoversClass(TestCaseParents::class)]
#[UsesClass(ClaimedTestKind::class)]
#[UsesClass(DeclaredNames::class)]
#[UsesClass(PhpDeclarations::class)]
#[UsesClass(PhpNameScope::class)]
#[UsesClass(PhpTokens::class)]
#[UsesClass(PhpLooseScan::class)]
#[UsesClass(Checkout::class)]
#[UsesClass(CheckoutFileNames::class)]
final class DeclaredTestsTest extends TestCase
{
    private const string CART_TEST = "<?php\n\nnamespace Shop\\Tests;\n\nuse PHPUnit\\Framework\\TestCase;\n\nfinal class CartTest extends TestCase\n{\n    public function testSaves(): void\n    {\n    }\n\n    private function buildsCart(): void\n    {\n    }\n}\n";

    private string $root;

    public function testADeclaredTestClassAndTestMethodAreFoundByTheirExactNames(): void
    {
        $this->write('tests/CartTest.php', self::CART_TEST);

        self::assertSame(
            [DeclarationSearch::Declared, DeclarationSearch::Declared, DeclarationSearch::Declared, DeclarationSearch::Declared],
            [$this->search('CartTest'), $this->search('CartTest::testSaves'), $this->search('testSaves'), $this->search('Shop\Tests\CartTest::testSaves()')],
        );
    }

    public function testATestTheHeadDoesNotDeclareIsNotFound(): void
    {
        $this->write('tests/CartTest.php', self::CART_TEST);

        self::assertSame(
            [DeclarationSearch::NotFound, DeclarationSearch::NotFound, DeclarationSearch::NotFound],
            [$this->search('OrderTest'), $this->search('CartTest::testRefunds'), $this->search('testRefunds')],
        );
    }

    public function testAReferenceACommentAndAnOrdinaryHelperProveNoTestExists(): void
    {
        $this->write('tests/CartTest.php', self::CART_TEST);
        $this->write('src/Uses.php', "<?php\n\n// class OrderTest { function testRefunds() {} }\nfinal class Uses\n{\n    public function run(): void\n    {\n        new OrderTest();\n    }\n\n    public function testHelper(): void\n    {\n    }\n}\n");

        self::assertSame(
            [DeclarationSearch::NotFound, DeclarationSearch::NotFound, DeclarationSearch::NotFound, DeclarationSearch::NotFound],
            [$this->search('OrderTest'), $this->search('testRefunds'), $this->search('Uses::testHelper'), $this->search('CartTest::buildsCart')],
        );
    }

    public function testAGlobalTargetMatchesOnlyAGlobalTestClass(): void
    {
        $this->write('tests/CartTest.php', self::CART_TEST);

        self::assertSame(
            [DeclarationSearch::NotFound, DeclarationSearch::NotFound],
            [$this->search('\CartTest'), $this->search('\CartTest::testSaves')],
        );

        $this->write('tests/Global/CartTest.php', str_replace("namespace Shop\\Tests;\n\n", '', self::CART_TEST));

        self::assertSame(
            [DeclarationSearch::Declared, DeclarationSearch::Declared, DeclarationSearch::Declared],
            [$this->search('\CartTest'), $this->search('\CartTest::testSaves()'), $this->search('\Shop\Tests\CartTest::testSaves')],
        );
    }

    public function testANonPublicOrAbstractTestNamedMethodProvesNoTest(): void
    {
        $this->write('tests/CartTest.php', "<?php\n\nnamespace Shop\\Tests;\n\nabstract class CartTest extends \\PHPUnit\\Framework\\TestCase\n{\n    private function testData(): void\n    {\n    }\n\n    protected static function testFixture(): void\n    {\n    }\n\n    abstract public function testShape(): void;\n\n    #[Test]\n    final public static function testSaves(): void\n    {\n    }\n}\n");

        self::assertSame(
            [DeclarationSearch::Uncertain, DeclarationSearch::Uncertain, DeclarationSearch::Uncertain, DeclarationSearch::Declared],
            [$this->search('CartTest::testData'), $this->search('CartTest::testFixture'), $this->search('CartTest::testShape'), $this->search('CartTest::testSaves')],
        );
    }

    public function testATestNamedMethodOfAnInterfaceOrTraitProvesNoTest(): void
    {
        $this->write('tests/CartTest.php', "<?php\n\nnamespace Shop\\Tests;\n\ninterface CartTest\n{\n    public function testSaves(): void;\n}\n\ntrait OrderTest\n{\n    public function testRefunds(): void\n    {\n    }\n}\n");

        self::assertSame(
            [DeclarationSearch::NotFound, DeclarationSearch::NotFound, DeclarationSearch::NotFound, DeclarationSearch::NotFound],
            [$this->search('CartTest::testSaves'), $this->search('OrderTest::testRefunds'), $this->search('CartTest'), $this->search('OrderTest')],
        );
    }

    public function testAClassNamedLikeATestMethodIsSearchedAsAClass(): void
    {
        $this->write('tests/OrderTest.php', "<?php\n\nnamespace Shop\\Tests;\n\nfinal class OrderTest\n{\n    public function testCartTest(): void\n    {\n    }\n}\n");

        self::assertSame(DeclarationSearch::NotFound, $this->search('TestCartTest'));

        $this->write('tests/TestCartTest.php', "<?php\n\nnamespace Shop\\Tests;\n\nfinal class TestCartTest extends KernelTestCase\n{\n}\n");

        self::assertSame(DeclarationSearch::Declared, $this->search('TestCartTest'));
    }

    public function testABareTargetThatCouldBeAClassOrAMethodIsUncertain(): void
    {
        $this->write('tests/OrderTest.php', "<?php\n\nnamespace Shop\\Tests;\n\nfinal class OrderTest\n{\n    public function testCartTest(): void\n    {\n    }\n}\n");

        self::assertSame(DeclarationSearch::Uncertain, $this->search('testCartTest'));
    }

    public function testATargetWithAnEmptyClassOrMethodIsUncertain(): void
    {
        $this->write('tests/CartTest.php', self::CART_TEST);

        self::assertSame(
            [DeclarationSearch::Uncertain, DeclarationSearch::Uncertain, DeclarationSearch::Uncertain],
            [$this->search('CartTest::'), $this->search('CartTest::()'), $this->search('::testSaves')],
        );
    }

    public function testATestDeclaredTwiceProvesNothing(): void
    {
        $this->write('tests/CartTest.php', self::CART_TEST);
        $this->write('tests/Other/CartTest.php', str_replace('Shop\Tests', 'Shop\Tests\Other', self::CART_TEST));

        self::assertSame(DeclarationSearch::Uncertain, $this->search('CartTest'));
        self::assertSame(DeclarationSearch::Declared, $this->search('Shop\Tests\Other\CartTest'));
    }

    public function testAMethodCountsOnlyForTheClassOfItsOwnFile(): void
    {
        $this->write('tests/CartTest.php', "<?php\n\nnamespace Shop\\Tests;\n\nfinal class CartTest\n{\n}\n");
        $this->write('tests/CartTestTrait.php', "<?php\n\nnamespace Shop\\Tests;\n\ntrait CartTest\n{\n    public function testRefunds(): void\n    {\n    }\n}\n");

        self::assertSame(
            [DeclarationSearch::NotFound, DeclarationSearch::NotFound, DeclarationSearch::Uncertain],
            [$this->search('CartTest::testRefunds'), $this->search('testRefunds'), $this->search('CartTest')],
        );
    }

    public function testABareMethodOfAClassDeclaredAgainInAFileWithoutTheMethodIsUncertain(): void
    {
        $this->write('tests/CartTest.php', self::CART_TEST);
        $this->write('tests/Again/CartTest.php', "<?php\n\nnamespace Shop\\Tests;\n\nfinal class CartTest\n{\n}\n");

        self::assertSame(DeclarationSearch::Uncertain, $this->search('testSaves'));
    }

    public function testABareMethodStaysDeclaredBesideAClassOfTheSameShortNameInAnotherNamespace(): void
    {
        $this->write('tests/CartTest.php', self::CART_TEST);
        $this->write('tests/Other/CartTest.php', "<?php\n\nnamespace Shop\\Other;\n\nfinal class CartTest\n{\n}\n");

        self::assertSame(DeclarationSearch::Declared, $this->search('testSaves'));
    }

    public function testAClassThatExtendsNoTestCaseProvesNoTest(): void
    {
        $this->write('src/SpeedTest.php', "<?php\n\nnamespace App;\n\nfinal class SpeedTest\n{\n    public function testConnection(string \$endpoint): bool\n    {\n        return false;\n    }\n}\n");
        $this->write('src/LoadTest.php', "<?php\n\nnamespace App;\n\nfinal class LoadTest extends Probe\n{\n    public function testThroughput(): void\n    {\n    }\n}\n");

        self::assertSame(
            [DeclarationSearch::Uncertain, DeclarationSearch::Uncertain, DeclarationSearch::Uncertain, DeclarationSearch::Uncertain, DeclarationSearch::Uncertain],
            [$this->search('testConnection'), $this->search('SpeedTest::testConnection'), $this->search('SpeedTest'), $this->search('LoadTest::testThroughput'), $this->search('LoadTest')],
        );
    }

    public function testAMethodOfAShortClassNameDeclaredInTwoNamespacesIsUncertain(): void
    {
        $this->write('A.php', '<?php namespace A; class CartTest extends \\PHPUnit\\Framework\\TestCase {}');
        $this->write('B.php', '<?php namespace B; class CartTest extends \\PHPUnit\\Framework\\TestCase { public function testSaves() {} }');

        self::assertSame(
            [DeclarationSearch::Uncertain, DeclarationSearch::Uncertain, DeclarationSearch::NotFound, DeclarationSearch::Declared],
            [$this->search('CartTest'), $this->search('CartTest::testSaves'), $this->search('A\CartTest::testSaves'), $this->search('B\CartTest::testSaves')],
        );
    }

    public function testAMethodOfAClassDeclaredAgainAsAnotherKindIsUncertain(): void
    {
        $this->write('tests/CartTest.php', self::CART_TEST);
        $this->write('tests/CartTestTrait.php', "<?php\n\nnamespace Shop\\Tests;\n\ntrait CartTest\n{\n}\n");

        self::assertSame(DeclarationSearch::Uncertain, $this->search('CartTest::testSaves'));
    }

    public function testATargetReadAsAnotherKindThanTheClaimNamesIsUncertain(): void
    {
        $this->write('tests/CartTest.php', self::CART_TEST);
        $checkout = new Checkout($this->root);

        self::assertSame(
            [DeclarationSearch::Uncertain, DeclarationSearch::Uncertain, DeclarationSearch::Uncertain],
            [DeclaredTests::find($checkout, 'CartTest', ClaimedTestKind::TestMethod), DeclaredTests::find($checkout, 'CartTest::testSaves', ClaimedTestKind::TestClass), DeclaredTests::find($checkout, 'testSaves', ClaimedTestKind::TestClass)],
        );
        self::assertSame(
            [DeclarationSearch::Declared, DeclarationSearch::Declared, DeclarationSearch::Declared],
            [DeclaredTests::find($checkout, 'CartTest', ClaimedTestKind::TestClass), DeclaredTests::find($checkout, 'CartTest::testSaves', ClaimedTestKind::TestMethod), DeclaredTests::find($checkout, 'testSaves', ClaimedTestKind::TestMethod)],
        );
    }

    public function testAnUnparsableFileMakesTheTestUncertain(): void
    {
        $this->write('tests/CartTest.php', "<?php\nfinal class CartTest {\n    public function testSaves( {\n");

        self::assertSame(DeclarationSearch::Uncertain, $this->search('CartTest::testSaves'));
    }

    public function testARegularFileAtTheExactPathIsDeclaredAndAMissingOneIsNotFound(): void
    {
        $this->write('src/Cart.php', "<?php\n");
        $checkout = new Checkout($this->root);

        self::assertSame(DeclarationSearch::Declared, CheckedOutFile::existenceOf($checkout, 'src/Cart.php'));
        self::assertSame(DeclarationSearch::NotFound, CheckedOutFile::existenceOf($checkout, 'src/Order.php'));
    }

    public function testADirectoryALinkAndAnUnsafePathLeaveTheFileUncertain(): void
    {
        $this->write('src/Cart.php', "<?php\n");
        symlink($this->root.'/src/Cart.php', $this->root.'/src/Link.php');
        $checkout = new Checkout($this->root);

        self::assertSame(
            [DeclarationSearch::Uncertain, DeclarationSearch::Uncertain, DeclarationSearch::Uncertain, DeclarationSearch::Uncertain, DeclarationSearch::Uncertain],
            [
                CheckedOutFile::existenceOf($checkout, 'src'),
                CheckedOutFile::existenceOf($checkout, 'src/Link.php'),
                CheckedOutFile::existenceOf($checkout, '../Cart.php'),
                CheckedOutFile::existenceOf($checkout, '/etc/hosts'),
                CheckedOutFile::existenceOf($checkout, '.git/config'),
            ],
        );
    }

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/declared-tests-'.bin2hex(random_bytes(6));
        mkdir($this->root, 0o777, true);
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->root);
    }

    private function write(string $path, string $content): void
    {
        $directory = dirname($this->root.'/'.$path);
        if (!is_dir($directory)) {
            mkdir($directory, 0o777, true);
        }
        file_put_contents($this->root.'/'.$path, $content);
    }

    private function search(string $target): DeclarationSearch
    {
        return DeclaredTests::find(new Checkout($this->root), $target, ClaimedTestKind::Either);
    }
}
