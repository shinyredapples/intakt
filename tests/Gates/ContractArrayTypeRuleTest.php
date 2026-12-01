<?php

declare(strict_types=1);

namespace Intakt\Tests\Gates;

use Intakt\Gates\PhpStan\ContractArrayTypeRule;
use Intakt\Gates\PhpStan\ContractArrayTypes;
use Intakt\Gates\PhpStan\ContractBoundary;
use Intakt\Gates\PhpStan\ContractMemberTypes;
use Intakt\Gates\PhpStan\ContractSignatureTypes;
use Intakt\Gates\PhpStan\ContractTraitArrayTypeRule;
use Intakt\Gates\PhpStan\TraitCompositionRules;
use Intakt\Gates\PhpStan\TraitMethodOrigin;
use Intakt\Gates\PhpStan\TraitMethodVisibility;
use Intakt\Gates\PhpStan\TraitPhpDoc;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Type\FileTypeMapper;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use ReflectionMethod;

/**
 * @extends PhpStanRuleTestCase<ContractArrayRules>
 */
#[CoversClass(ContractArrayTypeRule::class)]
#[CoversClass(ContractArrayTypes::class)]
#[CoversClass(ContractBoundary::class)]
#[CoversClass(ContractMemberTypes::class)]
#[CoversClass(ContractSignatureTypes::class)]
#[CoversClass(ContractTraitArrayTypeRule::class)]
#[CoversClass(TraitMethodOrigin::class)]
#[CoversClass(TraitMethodVisibility::class)]
#[CoversClass(TraitPhpDoc::class)]
#[CoversClass(TraitCompositionRules::class)]
final class ContractArrayTypeRuleTest extends PhpStanRuleTestCase
{
    private const string PROTECTED_STORAGE = "<?php\nnamespace Intakt\\Core\\Sample\\Contract;\n/** @template T */\nabstract class Storage {\n    /** @param T \$items */\n    protected function __construct(public mixed \$items) {\n    }\n}\n";
    private const string GENERIC_TRAIT = "<?php\nnamespace Intakt\\Core\\Sample\\Domain;\n/** @template U */\ntrait Stores {\n    /** @param U \$items */\n    public function __construct(\n        /** @var list<\\stdClass> */\n        private mixed \$items,\n    ) {\n        \$this->items = [];\n    }\n}\n";
    private const string RESULT_TRAITS = "<?php\nnamespace Intakt\\Core\\Sample\\Domain;\ntrait Result {\n    /** @return list<int> */\n    public function read(): array { return [1]; }\n}\ntrait Other {\n    /** @return list<int> */\n    public function read(): array { return [2]; }\n}\ntrait Guarded {\n    /** @return list<int> */\n    protected function read(): array { return [3]; }\n}\ntrait Wanted {\n    /** @return list<int> */\n    abstract public function read(): array;\n}\ntrait Nested {\n    use Result { read as private; read as public exposed; read as protected hidden; }\n}\ntrait Held {\n    /** @return list<int> */\n    abstract protected function read(): array;\n}\ntrait Loose {\n    /** @return list<\\stdClass> */\n    abstract public function read(): array;\n}\ntrait Joined {\n    use Wanted, Guarded;\n}\ntrait Wanting {\n    use Wanted;\n}\ntrait WantedStatic {\n    /** @return list<int> */\n    abstract public static function read(): array;\n}\ntrait GuardedStatic {\n    /** @return list<int> */\n    protected static function read(): array { return [4]; }\n}\ntrait Built {\n    /** @param list<int> \$items */\n    public function __construct(array \$items) {}\n}\n";

    public function testAContractMethodReturningAnArrayShapeFailsStaticAnalysis(): void
    {
        $this->assertRuleRejects('contract-array-shape-return', 'src/Core/Sample/Contract/Summary.php:12 intakt.contractArrayType Method Intakt\Core\Sample\Contract\Summary::totals() returns array{title: string, count: int}');
    }

    public function testTheFindingSaysHowToComply(): void
    {
        $this->assertRuleRejects('contract-array-shape-return', 'pass a readonly value object, or a list<Object> or array<string, Object> of objects or enums.');
    }

    public function testAContractMethodTakingAListOfStringsFailsStaticAnalysis(): void
    {
        $this->assertRuleRejects('contract-array-scalar-list-parameter', 'src/Core/Sample/Contract/Labels.php:12 intakt.contractArrayType Method Intakt\Core\Sample\Contract\Labels::add() parameter $names is typed list<string>');
    }

    public function testAContractMethodTakingAnUntypedArrayFailsStaticAnalysis(): void
    {
        $this->assertRuleRejects('contract-array-untyped-parameter', 'src/Core/Sample/Contract/Options.php:9 intakt.contractArrayType Method Intakt\Core\Sample\Contract\Options::apply() parameter $options is typed array');
    }

    public function testAContractMethodReturningANullableArrayShapeFailsStaticAnalysis(): void
    {
        $this->assertRuleRejects('contract-array-nullable-shape-return', 'src/Core/Sample/Contract/Lookup.php:12 intakt.contractArrayType Method Intakt\Core\Sample\Contract\Lookup::find() returns array{id: int}|null');
    }

    public function testAPromotedPublicPropertyTypedAsAnArrayShapeFailsStaticAnalysis(): void
    {
        $this->assertRuleRejects('contract-array-promoted-property', 'src/Core/Sample/Contract/Report.php:14 intakt.contractArrayType Property Intakt\Core\Sample\Contract\Report::$outcome is typed array{passed: bool, notes: string}');
    }

    public function testAPromotedPrivatePropertyOfAPublicConstructorFailsAsItsParameter(): void
    {
        $this->assertRuleRejects('contract-array-promoted-property', 'src/Core/Sample/Contract/Report.php:13 intakt.contractArrayType Method Intakt\Core\Sample\Contract\Report::__construct() parameter $counts is typed array<string, int>');
    }

    public function testAPromotedPublicPropertyIsReportedOnlyAsTheProperty(): void
    {
        self::assertCount(2, explode("\n", $this->ruleFindingsOf('contract-array-promoted-property')));
    }

    public function testAContractMethodReturningAnIntKeyedMapOfObjectsFailsStaticAnalysis(): void
    {
        $this->assertRuleRejects('contract-array-int-keyed-map', 'src/Core/Sample/Contract/Directory.php:14 intakt.contractArrayType Method Intakt\Core\Sample\Contract\Directory::byNumber() returns array<int, DateTimeImmutable>');
    }

    public function testAContractMethodReturningAMapOfObjectsWithAnyKeyFailsStaticAnalysis(): void
    {
        $this->assertRuleRejects('contract-array-int-keyed-map', 'src/Core/Sample/Contract/Directory.php:19 intakt.contractArrayType Method Intakt\Core\Sample\Contract\Directory::byAnyKey() returns array<DateTimeImmutable>');
    }

    public function testAContractWithListsOfObjectsPassesStaticAnalysis(): void
    {
        $this->assertRuleAccepts('contract-array-object-list');
    }

    public function testAContractWithMapsOfEnumsKeyedByStringPassesStaticAnalysis(): void
    {
        $this->assertRuleAccepts('contract-array-string-map-of-enums');
    }

    public function testAPrivateMethodOfAContractReturningAnArrayShapePassesStaticAnalysis(): void
    {
        $this->assertRuleAccepts('contract-array-private-method');
    }

    public function testAPublicMethodOutsideAContractFolderReturningAnArrayShapePassesStaticAnalysis(): void
    {
        $this->assertRuleAccepts('contract-array-outside-contract');
    }

    public function testAPluginContractMethodReturningAListOfIntsFailsStaticAnalysis(): void
    {
        $this->assertRuleRejects('contract-array-plugin-scalars', 'src/Plugin/Sample/Contract/Checks.php:12 intakt.contractArrayType Method Intakt\Plugin\Sample\Contract\Checks::exitCodes() returns list<int>');
    }

    public function testAContractMethodInAFolderBelowContractFailsStaticAnalysis(): void
    {
        $this->assertRuleRejects('contract-array-nested-folder', 'src/Core/Sample/Contract/Event/Happened.php:14 intakt.contractArrayType Method Intakt\Core\Sample\Contract\Event\Happened::labels() returns array<string, string>');
    }

    public function testAPromotedPropertyWhoseParameterTakesAnIntKeyedMapFailsAsItsParameter(): void
    {
        $this->assertRuleRejects('contract-array-promoted-normalized', 'src/Core/Sample/Contract/Batch.php:14 intakt.contractArrayType Method Intakt\Core\Sample\Contract\Batch::__construct() parameter $items is typed array<int, DateTimeImmutable>');
    }

    public function testAPromotedPropertyNormalizedToAListOfObjectsPassesAsTheProperty(): void
    {
        self::assertStringNotContainsString('Property', $this->ruleFindingsOf('contract-array-promoted-normalized'));
    }

    public function testAPromotedPropertyAndItsDifferingParameterBothFail(): void
    {
        self::assertCount(2, explode("\n", $this->ruleFindingsOf('contract-array-promoted-both-refused')));
    }

    public function testADifferingParameterOfAPrivateConstructorPassesStaticAnalysis(): void
    {
        $this->assertRuleAccepts('contract-array-private-normalized');
    }

    public function testADifferingParameterOfAPublicConstructorFillingAPrivatePropertyFailsStaticAnalysis(): void
    {
        $this->assertRuleRejects('contract-array-private-promoted-input', 'src/Core/Sample/Contract/Kept.php:14 intakt.contractArrayType Method Intakt\Core\Sample\Contract\Kept::__construct() parameter $items is typed array<int, stdClass>');
    }

    public function testAConstructorSpelledInUpperCaseIsJudgedLikeALowerCaseOne(): void
    {
        $this->assertRuleRejects('contract-array-upper-case-constructor', 'src/Core/Sample/Contract/Shouted.php:14 intakt.contractArrayType Method Intakt\Core\Sample\Contract\Shouted::__CONSTRUCT() parameter $items is typed array<int, stdClass>');
    }

    public function testAParameterNamedLikeAPropertyAParentPromotesIsJudgedAsAParameter(): void
    {
        $this->assertRuleRejects('contract-array-shadowed-parent-property', 'src/Core/Sample/Contract/Counted.php:14 intakt.contractArrayType Method Intakt\Core\Sample\Contract\Counted::__construct() parameter $items is typed list<int>');
    }

    public function testAnAllowedParameterOfAPublicConstructorPassesWhateverItsPrivatePropertyKeeps(): void
    {
        $this->assertRuleAccepts('contract-array-private-storage-wider');
    }

    public function testARefusedParameterOfAConstructorATraitFromAnotherFileBringsFailsStaticAnalysis(): void
    {
        $this->assertRuleRejects('contract-array-trait-constructor-params', 'src/Core/Sample/Contract/Batch.php:9 intakt.contractArrayType Method Intakt\Core\Sample\Contract\Batch::__construct() parameter $rejected is typed list<int>');
    }

    public function testAnAllowedParameterOfAConstructorATraitFromAnotherFileBringsPassesWhateverItsPropertyKeeps(): void
    {
        self::assertStringNotContainsString('$accepted', $this->ruleFindingsOf('contract-array-trait-constructor-params'));
    }

    public function testAConstructorOfATraitTheClassNamesInAnotherCaseIsJudgedByItsParamTagsNotItsProperties(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write('src/Core/Sample/Domain/Inputs.php', "<?php\nnamespace Intakt\\Core\\Sample\\Domain;\nuse stdClass;\ntrait Inputs {\n    /**\n     * @param list<int> \$rejected\n     * @param list<stdClass> \$accepted\n     */\n    public function __construct(\n        /** @var list<stdClass> */ protected array \$rejected,\n        /** @var array<int, stdClass> */ private array \$accepted,\n    ) {\n        \$this->rejected = array_map(static fn (int \$id): stdClass => (object) ['id' => \$id], \$rejected);\n    }\n}\n");
        $sandbox->write('src/Core/Sample/Contract/Batch.php', "<?php\nnamespace Intakt\\Core\\Sample\\Contract;\nuse Intakt\\Core\\Sample\\Domain\\inputs;\nfinal class Batch { use inputs; }\n");

        $findings = $this->ruleFindingsIn($sandbox);

        self::assertStringContainsString('parameter $rejected is typed list<int>', $findings);
        self::assertStringNotContainsString('parameter $accepted', $findings);
    }

    public function testAContractInheritingAListOfStringsFromAParentOutsideContractFailsStaticAnalysis(): void
    {
        $this->assertRuleRejects('contract-array-inherited-method', 'src/Core/Sample/Contract/Named.php:9 intakt.contractArrayType Method Intakt\Core\Sample\Contract\Named::names() returns list<string>');
    }

    public function testAMethodInheritedFromAContractParentIsReportedOnlyInTheParent(): void
    {
        $findings = explode("\n", $this->ruleFindingsOf('contract-array-contract-parent'));

        self::assertCount(1, $findings);
        self::assertStringStartsWith('src/Core/Sample/Contract/ListedBase.php:12 intakt.contractArrayType', $findings[0]);
    }

    public function testAContractExtendingABuiltInExceptionPassesStaticAnalysis(): void
    {
        $this->assertRuleAccepts('contract-array-builtin-parent');
    }

    public function testTheCaseMethodsPhpGivesAnEnumPassStaticAnalysis(): void
    {
        $this->assertRuleAccepts('contract-array-enum-cases');
    }

    public function testAMethodABuiltInInterfaceFixesPassesStaticAnalysis(): void
    {
        $this->assertRuleAccepts('contract-array-builtin-interface');
    }

    public function testAMethodOfAnOwnInterfaceReturningAnArrayShapeFailsStaticAnalysis(): void
    {
        $this->assertRuleRejects('contract-array-own-interface', 'src/Core/Sample/Contract/Exported.php:16 intakt.contractArrayType Method Intakt\Core\Sample\Contract\Exported::jsonSerialize() returns array{note: string}');
    }

    public function testAConditionalReturnExposingAListOfIntsOnOneBranchFailsStaticAnalysis(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write('src/Core/Sample/Contract/Lookup.php', "<?php\nnamespace Intakt\\Core\\Sample\\Contract;\ninterface Lookup {\n    /** @return (\$name is '' ? list<int> : \\stdClass) */\n    public function find(string \$name): array|\\stdClass;\n}\n");

        self::assertStringContainsString('Method Intakt\Core\Sample\Contract\Lookup::find() returns', $this->ruleFindingsIn($sandbox));
    }

    public function testAConditionalReturnOfAllowedBranchesPassesStaticAnalysis(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write('src/Core/Sample/Contract/Lookup.php', "<?php\nnamespace Intakt\\Core\\Sample\\Contract;\ninterface Lookup {\n    /** @return (\$name is '' ? list<\\stdClass> : \\stdClass) */\n    public function find(string \$name): array|\\stdClass;\n}\n");

        self::assertSame('', $this->ruleFindingsIn($sandbox));
    }

    public function testANullableArrayConstantOfTheLateStaticClassFailsStaticAnalysis(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write('src/Core/Sample/Contract/Reader.php', "<?php\nnamespace Intakt\\Core\\Sample\\Contract;\nabstract class Reader {\n    protected const array ITEMS = [1];\n    /** @return static::ITEMS */\n    public function read(): ?array { return null; }\n}\n");

        self::assertStringContainsString('Reader::read() returns array|null', $this->ruleFindingsIn($sandbox));
    }

    public function testAListOfATemplateWhoseDeclaredBoundIncludesAScalarFailsStaticAnalysis(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write('src/Core/Sample/Contract/Selection.php', "<?php\nnamespace Intakt\\Core\\Sample\\Contract;\ninterface Selection {\n    /**\n     * @template T of int|\\stdClass\n     * @param T \$value\n     * @return (T is \\stdClass ? list<T> : \\stdClass)\n     */\n    public function select(int|\\stdClass \$value): array|\\stdClass;\n}\n");

        self::assertStringContainsString('Method Intakt\Core\Sample\Contract\Selection::select() returns', $this->ruleFindingsIn($sandbox));
    }

    /**
     * @param list<string> $expected
     */
    #[TestWith(['/** @return list<string> */ public function read(): array { return []; }', 'use Reads;', ['Reader.php:4 Reader::read() returns list<string>', 'Reads.php:4 Reads::read() returns list<string>']], 'a method')]
    #[TestWith(['/** @return list<int> */ public function read(): array { return []; }', 'use Reads { read as protected; read as public exposed; }', ['Reader.php:4 Reader::exposed() returns list<int>', 'Reads.php:4 Reads::read() returns list<int>']], 'a public alias of a method made protected')]
    #[TestWith(['/** @return list<int> */ protected function read(): array { return []; }', 'use Reads { read as public; }', ['Reader.php:4 Reader::read() returns list<int>']], 'a protected method made public')]
    #[TestWith(['/** @return list<int> */ public function read(): array { return []; }', 'use Reads; /** @return list<\stdClass> */ public function read(): array { return []; }', ['Reads.php:4 Reads::read() returns list<int>']], 'a method the class declares itself')]
    #[TestWith(['/** @return list<\stdClass> */ public function read(): array { return []; }', 'use Reads;', []], 'a method returning a list of objects')]
    #[TestWith(['/** @param list<int> $items */ public function __construct(array $items) {}', 'use Reads;', ['Reader.php:4 Reader::__construct() parameter $items is typed list<int>', 'Reads.php:4 Reads::__construct() parameter $items is typed list<int>']], 'a constructor parameter')]
    #[TestWith(['/** @param list<int> $items */ public function __construct(private mixed $items) {}', 'use Reads;', ['Reader.php:4 Reader::__construct() parameter $items is typed list<int>', 'Reads.php:4 Reads::__construct() parameter $items is typed list<int>']], 'a promoted constructor parameter')]
    #[TestWith(['public function __construct(/** @var array<int, \DateTimeImmutable> */ public array $items) {}', 'use Reads;', ['Reader.php:4 Reader::$items is typed array<int, DateTimeImmutable>', 'Reads.php:4 Reads::$items is typed array<int, DateTimeImmutable>']], 'a promoted property')]
    #[TestWith(['private function __construct(/** @var list<int> */ public array $items) {}', 'use Reads;', ['Reader.php:4 Reader::$items is typed list<int>', 'Reads.php:4 Reads::$items is typed list<int>']], 'a promoted property of a private constructor')]
    #[TestWith(['/** @return T */ public function read(): mixed { return []; }', '/** @use Reads<list<int>> */ use Reads;', ['Reader.php:4 Reader::read() returns list<int>']], 'a template the class fills')]
    #[TestWith(['/** @param T $items */ public function __construct(private mixed $items) {}', '/** @use Reads<list<int>> */ use Reads;', ['Reader.php:4 Reader::__construct() parameter $items is typed list<int>']], 'a template of a constructor parameter')]
    #[TestWith(['/** @return T */ public function read(): mixed { return []; }', '/** @use Reads<list<\stdClass>> */ use Reads;', []], 'a template filled with a list of objects')]
    #[TestWith(['/** @return self::ITEMS */ public function read(): mixed { return []; }', 'use Reads; private const array ITEMS = [1];', ['Reader.php:4 Reader::read() returns array{1}']], 'a constant of the class')]
    #[TestWith(['/** @return static::ITEMS */ public function read(): mixed { return []; }', 'use Reads; private const array ITEMS = [1];', ['Reader.php:4 Reader::read() returns array{1}']], 'a constant of the late static class')]
    #[TestWith(['/** @param self::ITEMS $items */ public function __construct(private mixed $items) {}', 'use Reads; private const array ITEMS = [1];', ['Reader.php:4 Reader::__construct() parameter $items is typed array{1}']], 'a constant a constructor parameter takes')]
    #[TestWith(['private function __construct(/** @var self::ITEMS */ public mixed $items) {}', 'use Reads; private const array ITEMS = [1];', ['Reader.php:4 Reader::$items is typed array{1}']], 'a constant a promoted property keeps')]
    public function testAContractTraitIsJudgedOnItsDeclarationAndInTheContractClassThatUsesIt(string $member, string $body, array $expected): void
    {
        $sandbox = $this->emptySandbox();
        $templates = str_contains($member, ' T ') ? '/** @template T */' : '';
        $sandbox->write('src/Core/Sample/Contract/Reads.php', "<?php\nnamespace Intakt\\Core\\Sample\\Contract;\n{$templates}\ntrait Reads { {$member} }\n");

        foreach (['Sample/Contract/Reader', 'Consumer/Domain/Outside'] as $class) {
            $sandbox->write("src/Core/{$class}.php", "<?php\nnamespace Intakt\\Core\\".str_replace('/', '\\', dirname($class)).";\nuse Intakt\\Core\\Sample\\Contract\\Reads;\nfinal class ".basename($class)." { {$body} }\n");
        }

        $findings = $this->ruleFindingsIn($sandbox);
        preg_match_all('~(\w+\.php:\d+) intakt\.contractArrayType \w+ \S+\\\\(\w+::.+?): a module~', $findings, $found, PREG_SET_ORDER);
        $judged = array_map(static fn (array $finding): string => $finding[1].' '.$finding[2], $found);
        sort($judged);

        self::assertSame($expected, $judged, $findings);
    }

    #[TestWith(['Contract', ''], 'a contract trait in a full run')]
    #[TestWith(['Contract', 'src/Core/Sample/Contract/Reader.php'], 'a contract trait in a run over the class alone')]
    #[TestWith(['Domain', ''], 'a domain trait in a full run')]
    #[TestWith(['Domain', 'src/Core/Sample/Contract/Reader.php'], 'a domain trait in a run over the class alone')]
    public function testATraitMethodTheClassAlsoAliasesIsJudgedByItsDeclaration(string $folder, string $only): void
    {
        $found = $this->judgedIn($this->ruleFindingsIn($this->readerOf($folder, '/** @return list<int> */ public function read(): mixed { return [1]; }', 'use Reads { read as protected hidden; }'), $only));

        self::assertSame('Contract' === $folder && '' === $only ? ['Reader::read() returns list<int>', 'Reads::read() returns list<int>'] : ['Reader::read() returns list<int>'], $found);
    }

    /**
     * @param list<string> $expected
     */
    #[TestWith(['/** @return list<\stdClass> */ public function read(): array { return []; }', 'use Reads { read as protected hidden; }', []], 'a documented list of objects behind a native array')]
    #[TestWith(['/** @return list<\stdClass> */ public function read(): ?array { return []; }', 'use Reads { read as protected hidden; read as public shown; }', []], 'a nullable one under two aliases')]
    #[TestWith(['/** @return list<int> */ public function read(): ?array { return []; }', 'use Reads { READ as protected hidden; read as private again; }', ['Reader::read() returns list<int>|null']], 'an alias in another case')]
    #[TestWith(['/** @param list<int> $items */ public function read(mixed $items): void {}', 'use Reads { read as protected hidden; }', ['Reader::read() parameter $items is typed list<int>']], 'a parameter')]
    #[TestWith(['/** @param-out list<int> $items */ public function read(mixed &$items): void { $items = []; }', 'use Reads { read as protected hidden; }', ['Reader::read() parameter $items is written as list<int>']], 'a parameter written to')]
    #[TestWith(['/** @return T */ public function read(): mixed { return []; }', '/** @use Reads<list<int>> */ use Reads { read as protected hidden; }', ['Reader::read() returns list<int>']], 'a template the class fills')]
    #[TestWith(['/** @return T */ public function read(): mixed { return []; }', '/** @use Reads<list<\stdClass>> */ use Reads { read as protected hidden; }', []], 'a template filled with a list of objects')]
    #[TestWith(['/** @return self::ITEMS */ public function read(): mixed { return []; }', 'use Reads { read as protected hidden; } private const array ITEMS = [1];', ['Reader::read() returns array{1}']], 'a constant of the class')]
    #[TestWith(['/** @return static::ITEMS */ public function read(): ?array { return []; }', 'use Reads { read as protected hidden; } private const array ITEMS = [1];', ['Reader::read() returns array{1}|null']], 'a constant of the late static class')]
    #[TestWith(['/** @param list<int> $items */ public function __construct(private mixed $items) {}', 'use Reads { __construct as protected built; }', ['Reader::__construct() parameter $items is typed list<int>']], 'a promoted constructor parameter')]
    #[TestWith(['public function __construct(/** @var list<int> */ public mixed $items) {}', 'use Reads { __construct as protected built; }', ['Reader::$items is typed list<int>']], 'a promoted property')]
    #[TestWith(['/** @return list<int> */ private function read(): mixed { return []; }', 'use Wraps; } trait Wraps { use Reads { read as public; read as hidden; }', ['Reader::read() returns list<int>']], 'a nested trait that aliases it')]
    #[TestWith(['/** @return list<int> */ private function read(): mixed { return []; }', 'use Wraps { read as public shown; } } trait Wraps { use Reads;', ['Reader::shown() returns list<int>']], 'an alias of a method a nested trait brings')]
    public function testAnAliasedTraitMemberIsJudgedWithTheTypesItsDeclarationGivesTheClass(string $member, string $body, array $expected): void
    {
        self::assertSame($expected, $this->judgedIn($this->ruleFindingsIn($this->readerOf('Domain', $member, $body), 'src/Core/Sample/Contract/Reader.php')));
    }

    #[TestWith(['enum Reader { use Reads { read as protected hidden; } case One; }', 1], 'an enum')]
    #[TestWith(['function readers(): array { return [new class { use Reads { read as protected hidden; } }, new class { use Reads { read as private again; } }]; }', 2], 'two anonymous classes on one line')]
    #[TestWith(['abstract class Base { use Reads { read as private; } } function readers(): array { return [new class extends Base { /** @return list<int> */ public function load(): mixed { return []; } }, new class extends Base { /** @return list<int> */ public function load(): mixed { return []; } }]; }', 2], 'two that override a method a trait brings their parent')]
    public function testAnAliasedTraitMethodIsJudgedInEveryKindOfClassThatUsesIt(string $declaration, int $findings): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write('src/Core/Sample/Domain/Reads.php', "<?php\nnamespace Intakt\\Core\\Sample\\Domain;\ntrait Reads {\n    /** @return list<int> */\n    public function read(): mixed { return []; }\n    /** @return list<\\stdClass> */\n    public function load(): mixed { return []; }\n}\n");
        $sandbox->write('src/Core/Sample/Contract/Reader.php', "<?php\nnamespace Intakt\\Core\\Sample\\Contract;\nuse Intakt\\Core\\Sample\\Domain\\Reads;\n{$declaration}\n");

        self::assertSame($findings, substr_count($this->ruleFindingsIn($sandbox), '() returns list<int>'));
    }

    #[TestWith(['/** @return list<int> */ public function read(): array { return [1]; }', 'final class Reader { use Reads; }', 'read() returns list<int>'], 'a method')]
    #[TestWith(['/** @return list<int> */ public function read(): array { return [1]; }', 'final class Reader { use Reads { read as protected; read as public shown; } }', 'shown() returns list<int>'], 'an alias')]
    #[TestWith(['abstract public function read(): array;', 'abstract class Reader { use Reads; }', 'read() returns array'], 'an abstract method')]
    #[TestWith(['/** @return list<int> */ public function read(): array { return [1]; }', 'function readers(): array { return [new class { use Reads; }, new class {}]; }', 'read() returns list<int>'], 'a method of an anonymous class')]
    #[TestWith(['/** @return list<int> */ protected function read(): array { return [1]; }', 'function readers(): array { return [new class { use Reads { read as public; } }, new class {}]; }', 'read() returns list<int>'], 'a method an anonymous class makes public')]
    #[TestWith(['/** @return T */ public function read(): mixed { return []; }', 'final class Reader { /** @use Reads<list<int>> */ use Reads; }', 'read() returns list<int>'], 'a template the class fills')]
    #[TestWith(['/** @param list<int> $items */ public function __construct(array $items) {}', 'final class Reader { use Reads; }', '__construct() parameter $items is typed list<int>'], 'a constructor')]
    #[TestWith(['/** @param list<int> $items */ public function __construct(private mixed $items) {}', 'final class Reader { use Reads; }', '__construct() parameter $items is typed list<int>'], 'a promoted constructor parameter')]
    #[TestWith(['private function __construct(/** @var list<int> */ public array $items) {}', 'final class Reader { use Reads; }', '$items is typed list<int>'], 'a promoted property')]
    #[TestWith(['/** @return list<int> */ public function read(): array { return [1]; }', 'final class Reader extends Base {}', 'read() returns list<int>'], 'a method a parent under src takes')]
    #[TestWith(['/** @return list<int> */ public function read(): array { return [1]; }', 'final class Reader { use Wraps; }', 'read() returns list<int>'], 'a method a trait under src takes')]
    public function testAMemberOfAVendorTraitIsNotJudgedAndOneOfATraitUnderSrcIs(string $member, string $class, string $finding): void
    {
        $findings = $this->ruleFindingsIn($this->readersTakingATraitUnderSrcAndAVendors($member, $class));

        self::assertSame([[$finding], []], [$this->judgedInModule('Own', $findings), $this->judgedInModule('Vendors', $findings)]);
    }

    /**
     * @param list<string> $expected
     */
    #[TestWith(['/** @return list<int> */ public function read(): array { return [2]; }', ['read() returns list<int>']], 'a list of ints')]
    #[TestWith(['/** @return list<\stdClass> */ public function read(): array { return []; }', []], 'a list of objects')]
    public function testAMethodTheClassDeclaresItselfIsJudgedWhateverAVendorTraitReturns(string $own, array $expected): void
    {
        $findings = $this->ruleFindingsIn($this->readersTakingATraitUnderSrcAndAVendors('/** @return list<int> */ abstract public function read(): array;', "final class Reader { use Reads; {$own} }"));

        self::assertSame($expected, $this->judgedInModule('Vendors', $findings));
    }

    #[TestWith(['new class extends Base { /** @return list<\stdClass> */ public function read(): array { return []; } }, new class extends Base {}', 1], 'one that overrides the method')]
    #[TestWith(['new class { use Reads; /** @return list<\stdClass> */ public function read(): array { return []; } }, new class { use Reads; }', 1], 'one that declares it beside the trait')]
    #[TestWith(['new class extends Base { /** @return list<int> */ public function read(): array { return []; } }, new class extends Base {}', 2], 'one that overrides it with a list of ints')]
    #[TestWith(['new class extends Base { private function load(): void {} }, new class extends Base {}', 2], 'one that declares another method')]
    public function testEachOfTwoAnonymousClassesOnOneLineIsJudgedByTheMethodItHas(string $classes, int $findings): void
    {
        $sandbox = $this->readersTakingATraitUnderSrcAndAVendors('/** @return list<int> */ public function read(): array { return [1]; }', "function readers(): array { return [{$classes}]; }");

        self::assertSame(array_fill(0, $findings, 'read() returns list<int>'), $this->judgedInModule('Own', $this->ruleFindingsIn($sandbox)));
    }

    #[DataProvider('compositionsThatExcludeAnAbstractMethod')]
    public function testAnAbstractTraitMethodInsteadofExcludesIsJudgedAsPhpKeepsIt(string $folder, string $use): void
    {
        // because PHP keeps a class for the whole process, each case declares its classes in a namespace of its own
        $namespace = 'Intakt\Core\Sample\\'.$folder.'\Case'.hash('crc32b', $use);
        $sandbox = $this->emptySandbox();
        $sandbox->write("src/Core/Sample/{$folder}/Traits.php", "<?php\nnamespace {$namespace};\ntrait Required {\n    /** @return list<int> */\n    abstract public function read(): mixed;\n}\ntrait Preferred {\n    /** @return list<int> */\n    abstract protected function read(): mixed;\n}\ntrait Loose {\n    /** @return list<\\stdClass> */\n    abstract public function read(): mixed;\n}\ntrait Plain {\n    abstract public function read(): array;\n}\ntrait Wraps {\n    use Required, Preferred { Preferred::read insteadof Required; }\n}\n");
        $sandbox->write('src/Core/Sample/Contract/Reader.php', "<?php\nnamespace {$namespace};\nabstract class Reader {\n    {$use}\n}\n");

        foreach ([$folder.'/Traits', 'Contract/Reader'] as $file) {
            require_once $sandbox->root.'/src/Core/Sample/'.$file.'.php';
        }

        preg_match_all('~^src/Core/Sample/Contract/Reader\.php:3 .*Reader::(\w+)\(\) returns~m', $this->ruleFindingsIn($sandbox), $found);
        $class = $namespace.'\Reader';
        $refused = array_filter(['read', 'shown'], static fn (string $name): bool => method_exists($class, $name) && self::refusesAsPhpReflects(new ReflectionMethod($class, $name)));

        self::assertSame(array_values($refused), $found[1]);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function compositionsThatExcludeAnAbstractMethod(): iterable
    {
        foreach (['Contract', 'Domain'] as $folder) {
            foreach ([
                'a public one' => 'use Required, Preferred { Preferred::read insteadof Required; }',
                'a public one after the preferred one' => 'use Preferred, Required { Preferred::read insteadof Required; }',
                'a protected one' => 'use Preferred, Required { Required::read insteadof Preferred; }',
                'a public one made protected' => 'use Required, Preferred { Preferred::read insteadof Required; Required::read as protected; }',
                'a public one beside an allowed one' => 'use Required, Loose { Loose::read insteadof Required; }',
                'an allowed one' => 'use Loose, Required { Required::read insteadof Loose; }',
                'one without a PHPDoc beside an allowed one' => 'use Plain, Loose { Loose::read insteadof Plain; }',
                'each of two' => 'use Required, Loose { Required::read insteadof Loose; Loose::read insteadof Required; }',
                'each of two with an alias' => 'use Preferred, Required { Required::read insteadof Preferred; Preferred::read insteadof Required; Preferred::read as public shown; }',
                'one a nested trait excludes' => 'use Wraps;',
            ] as $case => $use) {
                yield $case.', '.$folder => [$folder, $use];
            }
        }
    }

    public function testAContractSpecializingAnInheritedContractSignatureToAListOfIntsFailsStaticAnalysis(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write('src/Core/Sample/Contract/Reader.php', "<?php\nnamespace Intakt\\Core\\Sample\\Contract;\n/** @template T */\ninterface Reader {\n    /** @return T */\n    public function read(): mixed;\n}\n");
        $sandbox->write('src/Core/Sample/Contract/ScalarReader.php', "<?php\nnamespace Intakt\\Core\\Sample\\Contract;\n/** @extends Reader<list<int>> */\ninterface ScalarReader extends Reader {\n}\n");

        $findings = $this->ruleFindingsIn($sandbox);

        self::assertStringContainsString('src/Core/Sample/Contract/ScalarReader.php:4 intakt.contractArrayType Method Intakt\Core\Sample\Contract\ScalarReader::read() returns list<int>', $findings);
        self::assertStringNotContainsString('Reader.php:', str_replace('ScalarReader.php:', '', $findings));
    }

    public function testAContractSpecializingAnInheritedContractSignatureToAListOfObjectsPassesStaticAnalysis(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write('src/Core/Sample/Contract/Reader.php', "<?php\nnamespace Intakt\\Core\\Sample\\Contract;\n/** @template T */\ninterface Reader {\n    /** @return T */\n    public function read(): mixed;\n}\n");
        $sandbox->write('src/Core/Sample/Contract/ObjectReader.php', "<?php\nnamespace Intakt\\Core\\Sample\\Contract;\n/** @extends Reader<list<\\stdClass>> */\ninterface ObjectReader extends Reader {\n}\n");

        self::assertSame('', $this->ruleFindingsIn($sandbox));
    }

    public function testAnInheritedPromotedInputSpecializedToAListOfObjectsPassesStaticAnalysis(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write('src/Core/Sample/Domain/Storage.php', "<?php\nnamespace Intakt\\Core\\Sample\\Domain;\n/** @template T of array */\nabstract class Storage {\n    /** @param T \$items */\n    public function __construct(private array \$items) {\n    }\n}\n");
        $sandbox->write('src/Core/Sample/Contract/Batch.php', "<?php\nnamespace Intakt\\Core\\Sample\\Contract;\nuse Intakt\\Core\\Sample\\Domain\\Storage;\nuse stdClass;\n/** @extends Storage<list<stdClass>> */\nfinal class Batch extends Storage {\n}\n");

        self::assertSame('', $this->ruleFindingsIn($sandbox));
    }

    public function testAnInheritedPromotedInputSpecializedToAListOfIntsFailsStaticAnalysis(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write('src/Core/Sample/Domain/Storage.php', "<?php\nnamespace Intakt\\Core\\Sample\\Domain;\n/** @template T of array */\nabstract class Storage {\n    /** @param T \$items */\n    public function __construct(private array \$items) {\n    }\n}\n");
        $sandbox->write('src/Core/Sample/Contract/Batch.php', "<?php\nnamespace Intakt\\Core\\Sample\\Contract;\nuse Intakt\\Core\\Sample\\Domain\\Storage;\n/** @extends Storage<list<int>> */\nfinal class Batch extends Storage {\n}\n");

        self::assertStringContainsString('Method Intakt\Core\Sample\Contract\Batch::__construct() parameter $items is typed list<int>', $this->ruleFindingsIn($sandbox));
    }

    public function testAnInheritedContractInputSpecializedToAListOfIntsFailsWhateverItsPropertyKeeps(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write('src/Core/Sample/Contract/Storage.php', "<?php\nnamespace Intakt\\Core\\Sample\\Contract;\nuse stdClass;\n/** @template T */\nabstract class Storage {\n    /** @param T \$items */\n    public function __construct(\n        /** @var list<stdClass> */\n        private mixed \$items,\n    ) {\n        \$this->items = [];\n    }\n}\n");
        $sandbox->write('src/Core/Sample/Contract/Batch.php', "<?php\nnamespace Intakt\\Core\\Sample\\Contract;\n/** @extends Storage<list<int>> */\nfinal class Batch extends Storage {\n}\n");

        self::assertStringContainsString('Batch::__construct() parameter $items is typed list<int>', $this->ruleFindingsIn($sandbox));
    }

    public function testAnInheritedTraitInputSpecializedToAListOfIntsFailsWhateverItsPropertyKeeps(): void
    {
        self::assertStringContainsString('Child::__construct() parameter $items is typed list<int>', $this->findingsOfAnInheritedTraitInput('list<int>'));
    }

    public function testAnInheritedTraitInputSpecializedToAListOfObjectsPassesStaticAnalysis(): void
    {
        self::assertSame('', $this->findingsOfAnInheritedTraitInput('list<\stdClass>'));
    }

    public function testATraitInputBoundToAListOfIntsByItsOwnClassFailsStaticAnalysis(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write('src/Core/Sample/Domain/Stores.php', self::GENERIC_TRAIT);
        $sandbox->write('src/Core/Sample/Contract/Batch.php', "<?php\nnamespace Intakt\\Core\\Sample\\Contract;\nuse Intakt\\Core\\Sample\\Domain\\Stores;\nfinal class Batch {\n    /** @use Stores<list<int>> */\n    use Stores;\n}\n");

        self::assertStringContainsString('Batch::__construct() parameter $items is typed list<int>', $this->ruleFindingsIn($sandbox));
    }

    public function testAnInheritedContractPropertySpecializedToAListOfIntsFailsStaticAnalysis(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write('src/Core/Sample/Contract/Storage.php', self::PROTECTED_STORAGE);
        $sandbox->write('src/Core/Sample/Contract/Batch.php', "<?php\nnamespace Intakt\\Core\\Sample\\Contract;\n/** @extends Storage<list<int>> */\nfinal class Batch extends Storage {\n}\n");

        self::assertStringContainsString('Property Intakt\Core\Sample\Contract\Batch::$items is typed list<int>', $this->ruleFindingsIn($sandbox));
    }

    public function testAnInheritedContractPropertySpecializedToAListOfObjectsPassesStaticAnalysis(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write('src/Core/Sample/Contract/Storage.php', self::PROTECTED_STORAGE);
        $sandbox->write('src/Core/Sample/Contract/Batch.php', "<?php\nnamespace Intakt\\Core\\Sample\\Contract;\n/** @extends Storage<list<\\stdClass>> */\nfinal class Batch extends Storage {\n}\n");

        self::assertSame('', $this->ruleFindingsIn($sandbox));
    }

    public function testAMethodABuiltInInterfaceFixesPassesThroughAGenericContractParentToo(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write('src/Core/Sample/Contract/Answer.php', "<?php\nnamespace Intakt\\Core\\Sample\\Contract;\n/** @template T */\nabstract class Answer implements \\JsonSerializable {\n    /** @return array{id: int} */\n    public function jsonSerialize(): array {\n        return ['id' => 1];\n    }\n}\n");
        $sandbox->write('src/Core/Sample/Contract/ObjectAnswer.php', "<?php\nnamespace Intakt\\Core\\Sample\\Contract;\n/** @extends Answer<\\stdClass> */\nfinal class ObjectAnswer extends Answer {\n}\n");

        self::assertSame('', $this->ruleFindingsIn($sandbox));
    }

    public function testAnInheritedPropertySpecializedWithTheChildsOwnTemplatePassesStaticAnalysis(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write('src/Core/Sample/Contract/Storage.php', "<?php\nnamespace Intakt\\Core\\Sample\\Contract;\n/** @template T */\nabstract class Storage {\n    protected function __construct(\n        /** @var T */\n        public mixed \$items,\n    ) {\n    }\n}\n");
        $sandbox->write('src/Core/Sample/Contract/Batch.php', "<?php\nnamespace Intakt\\Core\\Sample\\Contract;\n/**\n * @template T of object\n * @extends Storage<list<T>>\n */\nfinal class Batch extends Storage {\n}\n");

        self::assertSame('', $this->ruleFindingsIn($sandbox));
    }

    public function testAnInheritedInputOfTheChildsTemplateIsNotReadAsTheParentsTemplateOfThatName(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write('src/Core/Sample/Contract/Storage.php', "<?php\nnamespace Intakt\\Core\\Sample\\Contract;\n/**\n * @template A\n * @template B\n */\nabstract class Storage {\n    /** @param B \$kept */\n    protected function __construct(\n        /** @var A */\n        public mixed \$items,\n        protected mixed \$kept,\n    ) {\n    }\n}\n");
        $sandbox->write('src/Core/Sample/Contract/Batch.php', "<?php\nnamespace Intakt\\Core\\Sample\\Contract;\n/**\n * @template B of int\n * @extends Storage<list<B>, \\stdClass>\n */\nfinal class Batch extends Storage {\n}\n");

        self::assertStringContainsString('Property Intakt\Core\Sample\Contract\Batch::$items is typed list<B of int', $this->ruleFindingsIn($sandbox));
    }

    #[TestWith(['public function read(mixed &$result): void { $result = []; }', '@param-out array{id: int} $result', 'Reader::read() parameter $result is written as array{id: int}'], 'a method')]
    #[TestWith(['public function __construct(private mixed &$result) { $result = []; }', '@param-out list<int> $result', 'Reader::__construct() parameter $result is written as list<int>'], 'a promoted constructor parameter')]
    public function testAContractWritingAnArrayOfScalarsThroughAReferenceFailsStaticAnalysis(string $method, string $tag, string $expected): void
    {
        self::assertStringContainsString($expected, $this->findingsOfAReader($method, $tag));
    }

    public function testAContractWritingAListOfObjectsThroughAReferencePassesStaticAnalysis(): void
    {
        self::assertSame('', $this->findingsOfAReader('public function read(mixed &$result): void { $result = []; }', '@param-out list<\stdClass> $result'));
    }

    public function testAnInheritedReferenceSpecializedToAListOfIntsFailsStaticAnalysis(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write('src/Core/Sample/Contract/Writer.php', "<?php\nnamespace Intakt\\Core\\Sample\\Contract;\n/** @template T */\ninterface Writer {\n    /** @param-out T \$result */\n    public function write(mixed &\$result): void;\n}\n");
        $sandbox->write('src/Core/Sample/Contract/NumberWriter.php', "<?php\nnamespace Intakt\\Core\\Sample\\Contract;\n/** @extends Writer<list<int>> */\ninterface NumberWriter extends Writer {\n}\n");

        self::assertStringContainsString('NumberWriter::write() parameter $result is written as list<int>', $this->ruleFindingsIn($sandbox));
    }

    /**
     * @param list<string> $judged
     */
    #[TestWith(['use Result { read as private; read as public exposed; }', ['exposed']], 'the private original of a public alias')]
    #[TestWith(['use Result { read as public exposed; read as private; }', ['exposed']], 'the same written the other way round')]
    #[TestWith(['use Result { read as protected; Result::read as exposed; }', ['exposed']], 'an alias that keeps the visibility')]
    #[TestWith(['use Result { read as protected hidden; }', ['read']], 'a protected alias')]
    #[TestWith(['use Result { read as private hidden; read as public exposed; }', ['exposed', 'read']], 'an original kept public')]
    #[TestWith(['use Result { READ as PRIVATE; }', []], 'a private original in another case')]
    #[TestWith(['use Result { read as final; }', ['read']], 'a modifier that is no visibility')]
    #[TestWith(['use Guarded { read as public; read as final; }', []], 'a modifier without a visibility after one, which PHP applies to the original')]
    #[TestWith(['use Result { read as protected; read as final; }', ['read']], 'the same with a public original')]
    #[TestWith(['use Result { read as private; } public function read(): int { return 1; }', []], 'a method of the class itself')]
    #[TestWith(['use Guarded { read as public; read as exposed; }', ['read']], 'a guarded original made public')]
    #[TestWith(['use Result, Other { Result::read insteadof Other; Other::read as private hidden; }', ['read']], 'insteadof')]
    #[TestWith(['use Result, Other { Result::read insteadof Other; Other::read as public exposed; Result::read as private; }', ['exposed']], 'insteadof with an alias of the one left out')]
    #[TestWith(['use Nested;', ['exposed']], 'nested traits')]
    #[TestWith(['use Nested { exposed as private; hidden as public; }', ['hidden']], 'nested traits adapted again')]
    #[TestWith(['use Wanted, Result;', ['read']], 'an abstract method another trait implements')]
    #[TestWith(['use Wanted, Guarded;', []], 'a public abstract method a protected one implements')]
    #[TestWith(['use Guarded, Wanted;', []], 'the same traits in the other order')]
    #[TestWith(['use Held, Result;', ['read']], 'a protected abstract method a public one implements')]
    #[TestWith(['use Result, Held;', ['read']], 'the same two in the other order')]
    #[TestWith(['use Loose, Result;', ['read']], 'an abstract method documented as a list of objects')]
    #[TestWith(['use Result, Loose;', ['read']], 'the same documentation in the other order')]
    #[TestWith(['use Wanted, Guarded { Guarded::read as public; }', ['read']], 'an implementation made public')]
    #[TestWith(['use Wanted, Guarded { Guarded::read as public exposed; }', ['exposed']], 'a public alias of an implementation')]
    #[TestWith(['use Joined;', []], 'a nested trait that brings both')]
    #[TestWith(['use Wanting, Guarded;', []], 'an abstract method a nested trait brings')]
    #[TestWith(['use Wanted, Guarded; /** @return list<int> */ public function read(): array { return []; }', ['read']], 'a class that overrides both')]
    #[TestWith(['use Result, Guarded { Guarded::read insteadof Result; }', []], 'insteadof of the public one')]
    #[TestWith(['use Result, Guarded { Result::read insteadof Guarded; }', ['read']], 'insteadof of the protected one')]
    #[TestWith(['use WantedStatic, GuardedStatic;', []], 'static methods')]
    #[TestWith(['use Wanted { read as public exposed; read as protected exposed; read as protected; }', ['exposed']], 'two aliases of one name for an abstract method, the public one first')]
    #[TestWith(['use Wanted { read as protected hidden; read as public hidden; read as protected; }', []], 'the same two aliases in the other order')]
    #[TestWith(['use Held, Wanted;', []], 'two abstract methods, the protected one first')]
    #[TestWith(['use Wanted, Held;', ['read']], 'two abstract methods, the public one first')]
    public function testOnlyTheTraitMethodNamesThatEndPublicAreJudged(string $use, array $judged): void
    {
        self::assertSame($judged, $this->namesJudgedOfAReader($use));
    }

    public function testAPublicAliasOfAPrivateTraitMethodReturningAListOfObjectsPassesStaticAnalysis(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write('src/Core/Sample/Contract/Reader.php', "<?php\nnamespace Intakt\\Core\\Sample\\Contract;\ntrait Result {\n    /** @return list<\\stdClass> */\n    public function read(): array { return []; }\n}\nfinal class Reader {\n    use Result { read as private; read as public exposed; }\n}\n");

        self::assertSame('', $this->ruleFindingsIn($sandbox));
    }

    public function testAPublicAliasOfAPrivateTraitMethodAParentOutsideContractBringsFailsStaticAnalysis(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write('src/Core/Sample/Domain/Result.php', self::RESULT_TRAITS);
        $sandbox->write('src/Core/Sample/Domain/ReaderBase.php', "<?php\nnamespace Intakt\\Core\\Sample\\Domain;\nabstract class ReaderBase {\n    use Result { read as private; read as public exposed; }\n}\n");
        $sandbox->write('src/Core/Sample/Contract/Reader.php', "<?php\nnamespace Intakt\\Core\\Sample\\Contract;\nuse Intakt\\Core\\Sample\\Domain\\ReaderBase;\nfinal class Reader extends ReaderBase {\n}\n");

        self::assertSame(['exposed'], $this->namesIn($this->ruleFindingsIn($sandbox)));
    }

    #[TestWith(['exposed', 'exposed'], 'the same declaration twice')]
    #[TestWith(['exposed', 'shown'], 'an alias of its own in each branch')]
    public function testAClassDeclaredInBothBranchesOfAConditionIsJudgedOnThePublicTraitAliasOfEachBranch(string $first, string $second): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write('src/Core/Sample/Contract/Reader.php', "<?php\nnamespace Intakt\\Core\\Sample\\Contract;\ntrait Reads {\n    /** @return list<int> */\n    private function read(): array { return [1]; }\n}\nif (extension_loaded('example')) {\n    final class Reader {\n        use Reads { read as public {$first}; read as private; }\n    }\n} else {\n    final class Reader {\n        use Reads { read as public {$second}; read as private; }\n    }\n}\n");

        preg_match_all('~^\S+:(\d+) .*::(\w+)\(\) returns~m', $this->ruleFindingsIn($sandbox), $found);
        self::assertSame([['8', '12'], [$first, $second]], [$found[1], $found[2]]);
    }

    #[TestWith(['read as private; read as public exposed;'], 'the private original first')]
    #[TestWith(['read as public exposed; read as private;'], 'the public alias first')]
    public function testAnAnonymousClassIsJudgedOnlyOnItsPublicTraitAlias(string $adaptations): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write('src/Core/Sample/Contract/Reader.php', "<?php\nnamespace Intakt\\Core\\Sample\\Contract;\ntrait Reads {\n    /** @return list<int> */\n    private function read(): array { return [1]; }\n}\nfunction reader(): object {\n    return new class {\n        use Reads { {$adaptations} }\n    };\n}\n");

        $findings = array_values(array_filter(explode("\n", $this->ruleFindingsIn($sandbox)), static fn (string $line): bool => '' !== $line));
        self::assertCount(1, $findings, implode("\n", $findings));
        self::assertStringContainsString('::exposed() returns list<int>', $findings[0]);
    }

    public function testAConstructorATraitBringsIsJudgedOnlyWhileItEndsPublic(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write('src/Core/Sample/Domain/Result.php', self::RESULT_TRAITS);
        $sandbox->write('src/Core/Sample/Contract/Reader.php', "<?php\nnamespace Intakt\\Core\\Sample\\Contract;\nuse Intakt\\Core\\Sample\\Domain\\Built;\nfinal class Reader {\n    use Built { __construct as private; __construct as public exposed; }\n}\nfinal class Opened {\n    use Built { __construct as public; __construct as private hidden; }\n}\n");

        self::assertSame(['Opened::__construct', 'Reader::exposed'], $this->judgedNamesIn($this->ruleFindingsIn($sandbox)));
    }

    protected function ruleFor(string $root): ContractArrayRules
    {
        $types = self::getContainer()->getByType(FileTypeMapper::class);

        return new ContractArrayRules(new ContractArrayTypeRule($root, $types), new ContractTraitArrayTypeRule($root, $types, self::getContainer()->getByType(ReflectionProvider::class)));
    }

    private function findingsOfAReader(string $method, string $tag): string
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write('src/Core/Sample/Contract/Reader.php', "<?php\nnamespace Intakt\\Core\\Sample\\Contract;\nfinal class Reader {\n    /** {$tag} */\n    {$method}\n}\n");

        return $this->ruleFindingsIn($sandbox);
    }

    private static function refusesAsPhpReflects(ReflectionMethod $method): bool
    {
        return $method->isPublic() && ('array' === (string) $method->getReturnType() || str_contains((string) $method->getDocComment(), 'list<int>'));
    }

    private function readerOf(string $folder, string $member, string $body): Sandbox
    {
        $sandbox = $this->emptySandbox();
        $templates = str_contains($member, ' T ') ? '/** @template T */' : '';
        $sandbox->write("src/Core/Sample/{$folder}/Reads.php", "<?php\nnamespace Intakt\\Core\\Sample\\{$folder};\n{$templates}\ntrait Reads { {$member} }\n");
        $sandbox->write('src/Core/Sample/Contract/Reader.php', "<?php\nnamespace Intakt\\Core\\Sample\\Contract;\n".('Contract' === $folder ? '' : "use Intakt\\Core\\Sample\\{$folder}\\Reads;\n")."final class Reader { {$body} }\n");

        return $sandbox;
    }

    // in a folder that the gate does not exclude, because the test container finds only the classes of the files it analyzes
    private function readersTakingATraitUnderSrcAndAVendors(string $member, string $class): Sandbox
    {
        $sandbox = $this->emptySandbox();
        $templates = str_contains($member, ' T ') ? '/** @template T */' : '';

        foreach (['Own' => 'src/Core/Own/Domain', 'Vendors' => 'packages/vendors'] as $module => $folder) {
            $uses = "<?php\nnamespace Intakt\\Core\\{$module}\\%s;\nuse Fixture\\{$module}\\Reads;\n";
            $sandbox->write("{$folder}/Reads.php", "<?php\nnamespace Fixture\\{$module};\n{$templates}\ntrait Reads { {$member} }\n");
            $sandbox->write("src/Core/{$module}/Domain/Base.php", sprintf($uses, 'Domain')."abstract class Base { use Reads; }\n");
            $sandbox->write("src/Core/{$module}/Domain/Wraps.php", sprintf($uses, 'Domain')."trait Wraps { use Reads; }\n");
            $sandbox->write("src/Core/{$module}/Contract/Reader.php", sprintf($uses, 'Contract')."use Intakt\\Core\\{$module}\\Domain\\{Base, Wraps};\n{$class}\n");
        }

        return $sandbox;
    }

    /**
     * @return list<string>
     */
    private function judgedInModule(string $module, string $findings): array
    {
        preg_match_all("~^src/Core/{$module}/Contract/.*::(\\S+ .+?): a module~m", $findings, $found);

        return $found[1];
    }

    /**
     * @return list<string>
     */
    private function judgedIn(string $findings): array
    {
        preg_match_all('~\\\\(Read\w+::.+?): a module~', $findings, $found);
        sort($found[1]);

        return $found[1];
    }

    /**
     * @return list<string>
     */
    private function namesJudgedOfAReader(string $use): array
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write('src/Core/Sample/Domain/Result.php', self::RESULT_TRAITS);
        $sandbox->write('src/Core/Sample/Contract/Reader.php', "<?php\nnamespace Intakt\\Core\\Sample\\Contract;\nuse Intakt\\Core\\Sample\\Domain\\{Guarded, GuardedStatic, Held, Joined, Loose, Nested, Other, Result, Wanted, WantedStatic, Wanting};\nabstract class Reader {\n    {$use}\n}\n");

        return $this->namesIn($this->ruleFindingsIn($sandbox));
    }

    /**
     * @return list<string>
     */
    private function namesIn(string $findings): array
    {
        return array_map(static fn (string $name): string => str_replace('Reader::', '', $name), $this->judgedNamesIn($findings));
    }

    /**
     * @return list<string>
     */
    private function judgedNamesIn(string $findings): array
    {
        preg_match_all('~Method \S+\\\\(\w+::\w+)\(\)~', $findings, $matches);
        $names = array_values(array_unique($matches[1]));
        sort($names);

        return $names;
    }

    private function findingsOfAnInheritedTraitInput(string $argument): string
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write('src/Core/Sample/Domain/Stores.php', self::GENERIC_TRAIT);
        $sandbox->write('src/Core/Sample/Contract/ParentStorage.php', "<?php\nnamespace Intakt\\Core\\Sample\\Contract;\nuse Intakt\\Core\\Sample\\Domain\\Stores;\n/** @template T */\nabstract class ParentStorage {\n    /** @use Stores<T> */\n    use Stores;\n}\n");
        $sandbox->write('src/Core/Sample/Contract/Child.php', "<?php\nnamespace Intakt\\Core\\Sample\\Contract;\n/** @extends ParentStorage<{$argument}> */\nfinal class Child extends ParentStorage {\n}\n");

        return $this->ruleFindingsIn($sandbox);
    }
}
