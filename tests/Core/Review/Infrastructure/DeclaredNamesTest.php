<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\Infrastructure;

use Intakt\Core\Review\Contract\Checkout;
use Intakt\Core\Review\Domain\MissingNameClaim;
use Intakt\Core\Review\Infrastructure\CheckedOutFile;
use Intakt\Core\Review\Infrastructure\CheckoutFileNames;
use Intakt\Core\Review\Infrastructure\DeclarationSearch;
use Intakt\Core\Review\Infrastructure\DeclaredNames;
use Intakt\Core\Review\Infrastructure\PhpDeclaration;
use Intakt\Core\Review\Infrastructure\PhpDeclarations;
use Intakt\Core\Review\Infrastructure\PhpImports;
use Intakt\Core\Review\Infrastructure\PhpLooseScan;
use Intakt\Core\Review\Infrastructure\PhpMembers;
use Intakt\Core\Review\Infrastructure\PhpNameScope;
use Intakt\Core\Review\Infrastructure\PhpTokens;
use Intakt\Core\Review\Infrastructure\SoughtName;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(DeclaredNames::class)]
#[CoversClass(PhpDeclarations::class)]
#[CoversClass(PhpDeclaration::class)]
#[CoversClass(PhpNameScope::class)]
#[CoversClass(PhpTokens::class)]
#[CoversClass(PhpImports::class)]
#[CoversClass(PhpMembers::class)]
#[CoversClass(PhpLooseScan::class)]
#[UsesClass(SoughtName::class)]
#[UsesClass(MissingNameClaim::class)]
#[UsesClass(Checkout::class)]
#[UsesClass(CheckedOutFile::class)]
#[UsesClass(CheckoutFileNames::class)]
final class DeclaredNamesTest extends TestCase
{
    private const string UNCHANGED_FILE = "<?php\n\ndeclare(strict_types=1);\n\nnamespace Shop;\n\nuse Shop\\Money as Cash;\n\nfinal class Cart\n{\n    public const CURRENCY = 'EUR';\n\n    public function total(): int\n    {\n        return 1;\n    }\n}\n\nfunction helper(): void\n{\n}\n\nconst DEBUG = false;\n";
    private string $root;

    public function testAClassAFunctionAndAConstantInAnUnchangedFileAreFound(): void
    {
        $this->write('src/Cart.php', self::UNCHANGED_FILE);

        self::assertSame(DeclarationSearch::Declared, $this->search('Cart', 'class'));
        self::assertSame(DeclarationSearch::Declared, $this->search('helper', 'function'));
        self::assertSame(DeclarationSearch::Declared, $this->search('DEBUG', 'constant'));
    }

    public function testAMethodAndAClassConstantInAnUnchangedFileAreFoundButAnAbsentMethodIsNot(): void
    {
        $this->write('src/Cart.php', self::UNCHANGED_FILE);

        self::assertSame(DeclarationSearch::Declared, $this->search('Cart::total()', 'method'));
        self::assertSame(DeclarationSearch::Declared, $this->search('Cart::CURRENCY', 'constant'));
        self::assertSame(DeclarationSearch::NotFound, $this->search('Cart::refund()', 'method'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function nestedClassDeclarations(): iterable
    {
        yield 'in a function body' => ["function boot(): void\n{\n    class Cart\n    {\n    }\n}\n"];
        yield 'in a method body' => ["class Holder\n{\n    public function boot(): void\n    {\n        class Cart\n        {\n        }\n    }\n}\n"];
        yield 'in a method after top-level code' => ["\$ready = true;\nclass Holder\n{\n    public function boot(): void\n    {\n        class Cart\n        {\n        }\n    }\n}\n"];
    }

    #[DataProvider('nestedClassDeclarations')]
    public function testAClassOnlyDeclaredInsideABodyIsUncertain(string $source): void
    {
        $this->write('src/Boot.php', "<?php\nnamespace Shop;\n".$source);

        self::assertSame(DeclarationSearch::Uncertain, $this->search('Cart', 'class'));
    }

    public function testASecondDeclarationInsideAFunctionBodyMakesTheNameUncertain(): void
    {
        $this->write('src/Cart.php', "<?php\nnamespace Shop;\nclass Cart\n{\n}\n");
        $this->write('src/Boot.php', "<?php\nnamespace Shop;\nfunction boot(): void\n{\n    class Cart\n    {\n    }\n}\n");

        self::assertSame(DeclarationSearch::Uncertain, $this->search('Cart', 'class'));
    }

    public function testASecondDeclarationInsideABodyOfTheSameFileMakesTheNameUncertain(): void
    {
        $this->write('src/Cart.php', "<?php\nnamespace Shop;\nclass Cart\n{\n}\nfunction start(): void\n{\n    class Cart\n    {\n    }\n}\n");

        self::assertSame(DeclarationSearch::Uncertain, $this->search('Cart', 'class'));
    }

    public function testAClosingTagEndsTheStatementBeforeAReturn(): void
    {
        $this->write('src/Cart.php', "<?php\nnamespace Shop;\nconst FLAG = true ?><?php return;\nclass Cart\n{\n}\n");

        self::assertSame(DeclarationSearch::Uncertain, $this->search('Cart', 'class'));
    }

    public function testAClosingTagFollowedByMoreDeclarationsKeepsThemCertain(): void
    {
        $this->write('src/Cart.php', "<?php\nnamespace Shop;\nconst FLAG = true ?>\n<?php\nclass Cart\n{\n}\n");

        self::assertSame(DeclarationSearch::Declared, $this->search('Cart', 'class'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function filesPhpCannotParse(): iterable
    {
        yield 'an unclosed class' => ["<?php\nnamespace Shop;\nclass Cart {\n"];
        yield 'a stray closing brace' => ["<?php\nnamespace Shop;\nclass Cart {}\n}\n"];
    }

    #[DataProvider('filesPhpCannotParse')]
    public function testADeclarationInAFilePhpCannotParseIsUncertain(string $source): void
    {
        $this->write('src/Cart.php', $source);

        self::assertSame(DeclarationSearch::Uncertain, $this->search('Cart', 'class'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function functionNamesThatAreNoFunctionAfterCode(): iterable
    {
        yield 'a method' => ["class Holder\n{\n    public function helper(): void\n    {\n    }\n}\n"];
        yield 'a method of an anonymous class' => ["\$holder = new class {\n    public function helper(): void\n    {\n    }\n};\n"];
        yield 'a function import' => ["use function Other\\helper;\n"];
        yield 'a mixed group import' => ["use Other\\{function helper, const LIMIT};\n"];
    }

    #[DataProvider('functionNamesThatAreNoFunctionAfterCode')]
    public function testAFunctionNameAfterTopLevelCodeThatDeclaresNoFunctionIsNotFound(string $source): void
    {
        $this->write('src/Holder.php', "<?php\nnamespace Shop;\nreturn;\n".$source);

        self::assertSame(DeclarationSearch::NotFound, $this->search('\\Shop\\helper', 'function'));
    }

    public function testATraitImportAfterTopLevelCodeLeavesTheScopeCertain(): void
    {
        $this->write('src/Cart.php', "<?php\nnamespace Shop;\nclass Cart\n{\n}\n");
        $this->write('src/Caller.php', "<?php\nnamespace Shop;\n\$ready = true;\nclass Holder\n{\n    use Shared;\n}\n");

        self::assertSame(DeclarationSearch::Declared, $this->search('Cart', 'class'));
    }

    public function testTheNamespaceOperatorResolvesInTheCitedNamespaceOnly(): void
    {
        $this->write('src/Cart.php', "<?php\nnamespace Shop;\nclass Cart\n{\n}\nfunction helper(): void\n{\n}\n");
        $this->write('src/global.php', "<?php\nfunction slug(): void\n{\n}\n");
        $this->write('src/Caller.php', "<?php\nnamespace Shop;\nuse Other\\Cart;\n");

        self::assertSame(DeclarationSearch::Declared, $this->search('namespace\\Cart', 'class'));
        self::assertSame(DeclarationSearch::Declared, $this->search('namespace\\helper', 'function'));
        self::assertSame(DeclarationSearch::NotFound, $this->search('namespace\\slug', 'function'));
    }

    public function testAnImportWrittenInUpperCaseResolvesItsAlias(): void
    {
        $this->write('src/Cart.php', "<?php\nnamespace Shop;\nclass Cart\n{\n}\nfunction helper(): void\n{\n}\n");
        $this->write('src/Caller.php', "<?php\nnamespace Other;\nUSE Shop\\Cart AS Basket;\nUSE FUNCTION Shop\\helper AS help;\n");

        self::assertSame(DeclarationSearch::Declared, $this->search('Basket', 'class'));
        self::assertSame(DeclarationSearch::Declared, $this->search('help', 'function'));
    }

    public function testAConstantIsFoundWhateverTheLetterCaseOfItsNamespace(): void
    {
        $this->write('src/Flags.php', "<?php\nnamespace Shop;\nconst FLAG = 1;\n");

        self::assertSame(DeclarationSearch::Declared, $this->search('\\shop\\FLAG', 'constant'));
        self::assertSame(DeclarationSearch::NotFound, $this->search('\\Shop\\flag', 'constant'));
    }

    public function testACitedFileWithAnUpperCaseExtensionGivesItsScope(): void
    {
        $this->write('src/Source.PHP', "<?php\nnamespace Shop;\nclass Cart\n{\n}\n");

        self::assertSame(DeclarationSearch::Declared, $this->search('\\Shop\\Cart', 'class', 'src/Source.PHP'));
        self::assertSame(DeclarationSearch::Declared, $this->search('Cart', 'class', 'src/Source.PHP'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function sourcesThatOnlyMentionTheName(): iterable
    {
        yield 'a call' => ["<?php\nnamespace Shop;\nCart();\n"];
        yield 'an import' => ["<?php\nnamespace Shop;\nuse Other\\Cart;\n"];
        yield 'a class constant' => ["<?php\nnamespace Shop;\n\$name = Cart::class;\n"];
        yield 'a comment' => ["<?php\nnamespace Shop;\n// final class Cart {}\n/* class Cart {} */\n"];
        yield 'a string' => ["<?php\nnamespace Shop;\n\$code = 'class Cart {}';\n\$more = \"final class Cart {}\";\n"];
        yield 'an instantiation' => ["<?php\nnamespace Shop;\n\$cart = new Cart();\n"];
    }

    #[DataProvider('sourcesThatOnlyMentionTheName')]
    public function testAReferenceAnImportAClassConstantACommentAndAStringAreNoDeclaration(string $source): void
    {
        $this->write('src/Mention.php', $source);

        self::assertSame(DeclarationSearch::NotFound, $this->search('Cart', 'class'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function statementsBeforeADeclaration(): iterable
    {
        yield 'a return' => ["return;\n"];
        yield 'a braced early return' => ["if (PHP_VERSION_ID < 80000) {\n    return;\n}\n"];
        yield 'a goto' => ["goto end;\n"];
        yield 'a label' => ["end:\n"];
        yield 'an expression' => ["\$loaded = true;\n"];
        yield 'an exit' => ["exit;\n"];
        yield 'a function call' => ["bootstrap();\n"];
        yield 'an inline html block' => ["?>\nhtml\n<?php\n"];
    }

    #[DataProvider('statementsBeforeADeclaration')]
    public function testADeclarationAfterOtherTopLevelCodeIsUncertain(string $before): void
    {
        $this->write('src/Cart.php', "<?php\nnamespace Shop;\n".$before."class Cart\n{\n}\n");

        self::assertSame(DeclarationSearch::Uncertain, $this->search('Cart', 'class'));
    }

    public function testADeclarationInsideABlockIsUncertain(): void
    {
        $this->write('src/Cart.php', "<?php\nnamespace Shop;\nif (!class_exists(Cart::class)) {\n    class Cart\n    {\n    }\n}\n");

        self::assertSame(DeclarationSearch::Uncertain, $this->search('Cart', 'class'));
    }

    public function testAFunctionDeclaredInAConditionIsUncertain(): void
    {
        $this->write('src/helpers.php', "<?php\nif (!function_exists('helper')) {\n    function helper(): void\n    {\n    }\n}\n");

        self::assertSame(DeclarationSearch::Uncertain, $this->search('helper', 'function', 'src/helpers.php'));
    }

    public function testDeclarationsAfterOnlyNamespaceDeclareImportsAndEarlierDeclarationsAreCertain(): void
    {
        $this->write('src/Cart.php', "<?php\ndeclare(strict_types=1);\nnamespace Shop;\nuse Shop\\Money;\nuse function Shop\\helper;\n#[Attribute]\nfinal readonly class First\n{\n}\ninterface Second\n{\n}\nfunction helper(): void\n{\n}\nabstract class Cart\n{\n}\n");

        self::assertSame(DeclarationSearch::Declared, $this->search('Cart', 'class'));
    }

    public function testADeclarationInsideABracedNamespaceIsCertain(): void
    {
        $this->write('src/Cart.php', "<?php\nnamespace Shop {\n    class Cart\n    {\n    }\n}\n");

        self::assertSame(DeclarationSearch::Declared, $this->search('\\Shop\\Cart', 'class'));
    }

    public function testAnInterfaceIsNoProofOfAMissingClass(): void
    {
        $this->write('src/Priced.php', "<?php\nnamespace Shop;\ninterface Priced\n{\n}\n");

        self::assertSame(DeclarationSearch::NotFound, $this->search('Priced', 'class'));
        self::assertSame(DeclarationSearch::Declared, $this->search('Priced', 'interface'));
        self::assertSame(DeclarationSearch::Declared, $this->search('Priced', 'type'));
    }

    public function testATraitIsNoProofOfAMissingEnum(): void
    {
        $this->write('src/Status.php', "<?php\nnamespace Shop;\ntrait Status\n{\n}\n");

        self::assertSame(DeclarationSearch::NotFound, $this->search('Status', 'enum'));
    }

    public function testAnImportAliasResolvesTheNameInTheCitedFile(): void
    {
        $this->write('src/Domain/Cart.php', "<?php\nnamespace Shop\\Domain;\nclass Cart\n{\n}\n");
        $this->write('src/Other/Cart.php', "<?php\nnamespace Shop\\Other;\nclass Cart\n{\n}\n");
        $this->write('src/Caller.php', "<?php\nnamespace Shop;\nuse Shop\\Domain as D;\nuse Shop\\Other\\Cart as Basket;\n");

        self::assertSame(DeclarationSearch::Declared, $this->search('D\\Cart', 'class'));
        self::assertSame(DeclarationSearch::Declared, $this->search('Basket', 'class'));
        self::assertSame(DeclarationSearch::NotFound, $this->search('Cart', 'class'));
    }

    public function testAGroupImportAndAFunctionImportResolveTheName(): void
    {
        $this->write('src/Util.php', "<?php\nnamespace Lib\\Util;\nfunction slug(): void\n{\n}\nconst LIMIT = 1;\nclass Text\n{\n}\n");
        $this->write('src/Caller.php', "<?php\nnamespace Shop;\nuse Lib\\Util\\{Text};\nuse function Lib\\Util\\slug;\nuse const Lib\\Util\\LIMIT;\n");

        self::assertSame(DeclarationSearch::Declared, $this->search('Text', 'class'));
        self::assertSame(DeclarationSearch::Declared, $this->search('slug', 'function'));
        self::assertSame(DeclarationSearch::Declared, $this->search('LIMIT', 'constant'));
    }

    public function testAnImportBelowOtherCodeMakesTheScopeUncertain(): void
    {
        $this->write('src/Cart.php', "<?php\nnamespace Shop;\nclass Cart\n{\n}\n");
        $this->write('src/Caller.php', "<?php\nnamespace Shop;\n\$ready = true;\nuse Other\\Cart;\n");

        self::assertSame(DeclarationSearch::Uncertain, $this->search('Cart', 'class'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function declarationsBeforeAnImport(): iterable
    {
        yield 'a class' => ["class Caller\n{\n    public function run(): object\n    {\n        return new Cart();\n    }\n}\n"];
        yield 'a function' => ["function run(): object\n{\n    return new Cart();\n}\n"];
        yield 'a constant' => ["const KIND = Cart::class;\n"];
    }

    #[DataProvider('declarationsBeforeAnImport')]
    public function testAnImportBelowADeclarationMakesTheScopeUncertain(string $declaration): void
    {
        $this->write('src/Other/Cart.php', "<?php\nnamespace Other;\nclass Cart\n{\n}\n");
        $this->write('src/Caller.php', "<?php\nnamespace Shop;\n".$declaration."use Other\\Cart;\n");

        self::assertSame(DeclarationSearch::Uncertain, $this->search('Cart', 'class'));
    }

    public function testAnImportAboveTheDeclarationsOfANewNamespaceLeavesTheScopeCertain(): void
    {
        $this->write('src/Other/Cart.php', "<?php\nnamespace Other;\nclass Cart\n{\n}\n");
        $this->write('src/Caller.php', "<?php\nnamespace Shop;\nuse Other\\Cart;\nclass Caller\n{\n}\n");

        self::assertSame(DeclarationSearch::Declared, $this->search('Cart', 'class'));
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function fullyQualifiedImports(): iterable
    {
        yield 'a function' => ["use function \\Lib\\helper as run;\n", 'run', 'function'];
        yield 'a constant' => ["use const \\Lib\\LIMIT as MAX;\n", 'MAX', 'constant'];
        yield 'a function group' => ["use function \\Lib \\ {helper as run};\n", 'run', 'function'];
    }

    #[DataProvider('fullyQualifiedImports')]
    public function testAFullyQualifiedFunctionOrConstantImportKeepsItsKind(string $import, string $alias, string $kind): void
    {
        $this->write('src/Shop.php', "<?php\nnamespace Shop;\nfunction run(): void\n{\n}\nconst MAX = 2;\n");
        $this->write('src/Caller.php', "<?php\nnamespace Shop;\n".$import);

        self::assertSame(DeclarationSearch::NotFound, $this->search($alias, $kind));
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function repeatedMembers(): iterable
    {
        yield 'a method in two letter cases' => ["    public function total(): void\n    {\n    }\n\n    public function TOTAL(): void\n    {\n    }\n", 'Cart::total()', 'method'];
        yield 'a class constant twice' => ["    public const CURRENCY = 'EUR';\n    public const CURRENCY = 'USD';\n", 'Cart::CURRENCY', 'constant'];
    }

    #[DataProvider('repeatedMembers')]
    public function testAMemberDeclaredTwiceInOneClassIsUncertain(string $members, string $name, string $kind): void
    {
        $this->write('src/Cart.php', "<?php\nnamespace Shop;\nclass Cart\n{\n".$members."}\n");

        self::assertSame(DeclarationSearch::Uncertain, $this->search($name, $kind));
    }

    public function testAFileWithTwoNamespacesLeavesAnUnqualifiedNameUncertain(): void
    {
        $this->write('src/Cart.php', "<?php\nnamespace Shop;\nclass Cart\n{\n}\n");
        $this->write('src/Caller.php', "<?php\nnamespace A;\nclass One\n{\n}\nnamespace B;\nclass Two\n{\n}\n");

        self::assertSame(DeclarationSearch::Uncertain, $this->search('Cart', 'class'));
    }

    public function testAFunctionOfTheCitedNamespaceOrTheGlobalOneIsFound(): void
    {
        $this->write('src/global.php', "<?php\nfunction helper(): void\n{\n}\n");

        self::assertSame(DeclarationSearch::Declared, $this->search('helper', 'function'));
    }

    public function testTwoDeclarationsOfTheSameNameInSeparateFilesAreUncertain(): void
    {
        $this->write('src/A/Cart.php', "<?php\nnamespace Shop;\nclass Cart\n{\n}\n");
        $this->write('src/B/Cart.php', "<?php\nnamespace Shop;\nclass Cart\n{\n}\n");

        self::assertSame(DeclarationSearch::Uncertain, $this->search('Cart', 'class'));
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function hiddenSecondDeclarations(): iterable
    {
        yield 'a class after a named argument called class' => ["\$ready = true;\nfoo(class: 1);\nclass Cart\n{\n}\n", 'Cart', 'class'];
        yield 'a class after a named argument called class in a file PHP cannot parse' => ["\$ready = true;\nfoo(class: 1);\nclass Cart\n{\n}\n)\n", 'Cart', 'class'];
        yield 'a class after an attribute argument called class in a file PHP cannot parse' => ["\$ready = true;\n#[Route(class: Product::class)]\nclass Cart\n{\n}\n)\n", 'Cart', 'class'];
        yield 'a function in a closure passed to an anonymous class' => ["\$o = new class(function () {\n    function helper(): void\n    {\n    }\n}) {\n};\n", 'helper', 'function'];
        yield 'a function in a closure of a constant' => ["const MAKE = static function () {\n    function helper(): void\n    {\n    }\n};\n", 'helper', 'function'];
        yield 'a function in a closure of a parameter default' => ["function run(\$f = static function () {\n    function helper(): void\n    {\n    }\n}): void\n{\n}\n", 'helper', 'function'];
        yield 'a function in a closure of an attribute' => ["#[Attr(static function () {\n    function helper(): void\n    {\n    }\n})]\nclass Holder\n{\n}\n", 'helper', 'function'];
        yield 'a function in a closure of a class constant' => ["class Holder\n{\n    const MAKE = static function () {\n        function helper(): void\n        {\n        }\n    };\n}\n", 'helper', 'function'];
        yield 'a function in a closure of a property default' => ["class Holder\n{\n    public \\Closure \$make = static function () {\n        function helper(): void\n        {\n        }\n    };\n}\n", 'helper', 'function'];
    }

    #[DataProvider('hiddenSecondDeclarations')]
    public function testASecondDeclarationNoScanMayMissMakesTheNameUncertain(string $source, string $name, string $kind): void
    {
        $this->write('src/A/Shop.php', "<?php\nnamespace Shop;\nclass Cart\n{\n}\nfunction helper(): void\n{\n}\n");
        $this->write('src/B/Hidden.php', "<?php\nnamespace Shop;\n".$source);

        self::assertSame(DeclarationSearch::Uncertain, $this->search($name, $kind));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function delimitersInInterpolatedStrings(): iterable
    {
        yield 'a closing brace' => ['"$x}"'];
        yield 'a semicolon and a closing parenthesis' => ['"$x;)"'];
    }

    #[DataProvider('delimitersInInterpolatedStrings')]
    public function testADelimiterInsideAnInterpolatedStringDoesNotLiftANestedFunctionToAMethod(string $string): void
    {
        $this->write('src/Cart.php', "<?php\nnamespace Shop;\nclass Cart\n{\n    public function run(\$x): void\n    {\n        echo ".$string.";\n        function refund(): void\n        {\n        }\n    }\n}\n");

        self::assertSame(DeclarationSearch::NotFound, $this->search('Cart::refund()', 'method'));
    }

    public function testAMethodOfAClassThatMayNotBeDeclaredIsUncertain(): void
    {
        $this->write('src/Cart.php', "<?php\nnamespace Shop;\nreturn;\nclass Cart\n{\n    public function total(): void\n    {\n    }\n}\n");

        self::assertSame(DeclarationSearch::Uncertain, $this->search('Cart::total()', 'method'));
    }

    public function testAMethodNamedInsideABodyOfAnotherMethodIsNoMember(): void
    {
        $this->write('src/Cart.php', "<?php\nnamespace Shop;\nclass Cart\n{\n    public function total(): void\n    {\n        \$f = function () {};\n        \$o = new class {\n            public function nested(): void\n            {\n            }\n        };\n    }\n}\n");

        self::assertSame(DeclarationSearch::NotFound, $this->search('Cart::nested()', 'method'));
    }

    public function testAnUnreadableSymbolicLinkToAPhpFileLeavesTheLookupUncertain(): void
    {
        $this->write('src/Real.php', "<?php\nclass Real\n{\n}\n");
        symlink($this->root.'/src/Real.php', $this->root.'/src/Link.php');

        self::assertSame(DeclarationSearch::Uncertain, $this->search('\\Cart', 'class'));
    }

    public function testAFullyQualifiedNameNeedsNoCitedFile(): void
    {
        $this->write('src/Cart.php', "<?php\nnamespace Shop;\nclass Cart\n{\n}\n");

        self::assertSame(DeclarationSearch::Declared, $this->search('\\Shop\\Cart', 'class', 'missing.txt'));
        self::assertSame(DeclarationSearch::Uncertain, $this->search('Cart', 'class', 'missing.txt'));
    }

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/declared-names-'.bin2hex(random_bytes(6));
        mkdir($this->root, 0o777, true);
        $this->write('src/Caller.php', "<?php\nnamespace Shop;\n");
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

    private function search(string $name, string $kind, string $cited = 'src/Caller.php'): DeclarationSearch
    {
        $sought = SoughtName::of(new MissingNameClaim($name, $kind));
        self::assertNotNull($sought);

        return DeclaredNames::find(new Checkout($this->root), $sought, $cited);
    }
}
