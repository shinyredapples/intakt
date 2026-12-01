<?php

declare(strict_types=1);

namespace Intakt\Tests\Gates;

use Closure;
use Intakt\Gates\PhpStan\ComposedTraitMethod;
use Intakt\Gates\PhpStan\PhpUnitTestMethod;
use Intakt\Gates\PhpStan\SentenceTestName;
use Intakt\Gates\PhpStan\TestMethodCollector;
use Intakt\Gates\PhpStan\TestMethodSentenceRule;
use Intakt\Gates\PhpStan\TestProviderCollector;
use Intakt\Gates\PhpStan\TraitAliasCollector;
use Intakt\Gates\PhpStan\TraitComposition;
use Intakt\Gates\PhpStan\TraitCompositionRules;
use Intakt\Gates\PhpStan\TraitMethodDeclaration;
use Intakt\Gates\PhpStan\TraitMethodLineCollector;
use Intakt\Gates\PhpStan\TraitWalk;
use Override;
use PhpParser\Node;
use PhpParser\Node\Identifier;
use PhpParser\Node\Stmt\Trait_;
use PHPStan\Collectors\Collector;
use PHPStan\Parser\Parser;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\TestWith;
use ReflectionMethod;

/**
 * @extends PhpStanRuleTestCase<TestMethodSentenceRule>
 */
#[CoversClass(TestMethodSentenceRule::class)]
#[CoversClass(TraitAliasCollector::class)]
#[CoversClass(TraitMethodLineCollector::class)]
#[CoversClass(TraitMethodDeclaration::class)]
#[CoversClass(TraitComposition::class)]
#[CoversClass(TraitCompositionRules::class)]
#[CoversClass(ComposedTraitMethod::class)]
#[CoversClass(TraitWalk::class)]
#[CoversClass(TestMethodCollector::class)]
#[CoversClass(SentenceTestName::class)]
#[CoversClass(TestProviderCollector::class)]
#[CoversClass(PhpUnitTestMethod::class)]
final class TestMethodTraitAliasTest extends PhpStanRuleTestCase
{
    private const string FINDING = ' is not named as a sentence: name it test followed by at least three camel-case words that state the behavior, such as testTheFormIsSent().';

    private const string OWN_TEST_RUNS = "    public function testRuns(): void {}\n";

    /**
     * @var list<string>
     */
    private array $parsedFiles = [];

    private int $methodListReads = 0;

    public function testAShortAliasOfATraitUnderSourceIsReportedAtTheAliasInTheTestClass(): void
    {
        $this->assertRuleRejects('test-method-alias-of-src-trait', 'tests/VerifyTest.php:12 intakt.testMethodSentence Test method Intakt\Sample\VerifyTest::testVerify()'.self::FINDING);
    }

    public function testAShortTestMethodOfATraitUnderSourceThatStillRunsBesideItsAliasIsReportedAtTheAlias(): void
    {
        self::assertSame(
            'tests/VerifyTest.php:12 intakt.testMethodSentence Test method Intakt\Sample\VerifyTest::testVerify()'.self::FINDING."\n"
            .'tests/VerifyTest.php:13 intakt.testMethodSentence Test method Intakt\Sample\VerifyTest::testRuns()'.self::FINDING,
            $this->ruleFindingsOf('test-method-alias-of-src-trait'),
        );
    }

    public function testAShortAliasOfATraitTestMethodUnderTestsIsReportedAtTheAliasAndTheShortOriginalInTheTrait(): void
    {
        self::assertSame(
            'tests/SharedChecks.php:14 intakt.testMethodSentence Test method Intakt\Sample\SharedChecks::testRuns()'.self::FINDING."\n"
            .'tests/FirstTest.php:12 intakt.testMethodSentence Test method Intakt\Sample\FirstTest::testGo()'.self::FINDING,
            $this->ruleFindingsOf('test-method-alias-in-tests'),
        );
    }

    public function testATraitTestMethodExcludedByInsteadofIsNotReportedUnderTheNameItLost(): void
    {
        self::assertSame('tests/SecondChecks.php:9 intakt.testMethodSentence Test method Intakt\Sample\SecondChecks::testRuns()'.self::FINDING, $this->ruleFindingsOf('test-method-alias-insteadof'));
    }

    public function testOnlyAnAliasMadePublicIsReportedWhenOtherAliasesHideTheTraitTestMethod(): void
    {
        self::assertSame('tests/HiddenTest.php:14 intakt.testMethodSentence Test method Intakt\Sample\HiddenTest::testGo()'.self::FINDING, $this->ruleFindingsOf('test-method-alias-visibility'));
    }

    public function testAShortAliasInAWrapperTraitIsReportedOnceAtTheAliasInTheWrapper(): void
    {
        self::assertSame('tests/Wrapper.php:10 intakt.testMethodSentence Test method Intakt\Sample\Wrapper::testGo()'.self::FINDING, $this->ruleFindingsOf('test-method-alias-in-wrapper-trait'));
    }

    public function testAnAttributedTraitTestMethodUnderTestsIsReportedInTheTraitAndAtItsPublicAlias(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write('tests/MarkedTest.php', <<<'PHP_WRAP'
        <?php
        
        namespace Intakt\Sample;
        
        use PHPUnit\Framework\Attributes\Test;
        use PHPUnit\Framework\TestCase;
        
        trait MarkedChecks
        {
            #[Test]
            public function check(): void
            {
            }
        }
        
        final class MarkedTest extends TestCase
        {
            use MarkedChecks { check as checkAgain; }
        }
        PHP_WRAP);

        self::assertSame(
            'tests/MarkedTest.php:18 intakt.testMethodSentence Test method Intakt\Sample\MarkedTest::checkAgain()'.self::FINDING."\n"
            .'tests/MarkedTest.php:11 intakt.testMethodSentence Test method Intakt\Sample\MarkedChecks::check()'.self::FINDING,
            $this->ruleFindingsIn($sandbox),
        );
    }

    public function testOnlyTheAliasOfTheWrapperTraitThatInsteadofSelectsIsReported(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write('tests/PrecedenceTest.php', <<<'PHP_WRAP'
        <?php
        
        namespace Intakt\Sample;
        
        use PHPUnit\Framework\TestCase;
        
        trait LeftCheck { public function left(): void {} }
        trait RightCheck { public function right(): void {} }
        trait LeftWrapper { use LeftCheck { left as testGo; } }
        trait RightWrapper { use RightCheck { right as testGo; } }
        
        final class PrecedenceTest extends TestCase
        {
            use LeftWrapper, RightWrapper { RightWrapper::testGo insteadof LeftWrapper; }
        }
        PHP_WRAP);

        self::assertSame('tests/PrecedenceTest.php:10 intakt.testMethodSentence Test method Intakt\Sample\RightWrapper::testGo()'.self::FINDING, $this->ruleFindingsIn($sandbox));
    }

    public function testATraitMethodExcludedByInsteadofIsNotReportedAtItsAliasWhenTheWinnerSharesItsLine(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write('src/SameLineChecks.php', <<<'PHP'
            <?php

            namespace Intakt\Sample;

            trait SameLineLeft { public function testGo(): void {} } trait SameLineRight { public function testGo(): void {} }
            PHP);
        $sandbox->write('tests/SameLineTest.php', <<<'PHP_WRAP'
        <?php
        
        namespace Intakt\Sample;
        
        use PHPUnit\Framework\TestCase;
        
        final class SameLineTest extends TestCase
        {
            use SameLineLeft, SameLineRight {
                SameLineRight::testGo insteadof SameLineLeft;
                SameLineLeft::testGo as testTheLeftCheckRuns;
            }
        }
        PHP_WRAP);

        self::assertSame('', $this->ruleFindingsIn($sandbox));
    }

    public function testAShortAliasThatAWrapperOutsideTestsGivesATraitTestMethodUnderTestsIsReportedAtTheTestClass(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write('tests/WrappedChecks.php', "<?php\n\nnamespace Intakt\\Sample;\n\ntrait WrappedChecks { public function testTheCheckRuns(): void {} }\n");
        $sandbox->write('src/SourceWrapper.php', "<?php\n\nnamespace Intakt\\Sample;\n\ntrait SourceWrapper { use WrappedChecks { testTheCheckRuns as testGo; } }\n");
        $sandbox->write('tests/SourceWrappedTest.php', "<?php\n\nnamespace Intakt\\Sample;\n\nfinal class SourceWrappedTest extends \\PHPUnit\\Framework\\TestCase { use SourceWrapper; }\n");

        self::assertSame('tests/SourceWrappedTest.php:5 intakt.testMethodSentence Test method Intakt\Sample\SourceWrappedTest::testGo()'.self::FINDING, $this->ruleFindingsIn($sandbox));
    }

    public function testAShortTestMethodOfATraitUnderSourceAliasedTwiceIsReportedOnceAtTheFirstAlias(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write('src/TwiceChecks.php', "<?php\n\nnamespace Intakt\\Sample;\n\ntrait TwiceChecks { public function testRuns(): void {} }\n");
        $sandbox->write('tests/TwiceTest.php', <<<'PHP_WRAP'
        <?php
        
        namespace Intakt\Sample;
        
        final class TwiceTest extends \PHPUnit\Framework\TestCase
        {
            use TwiceChecks {
                testRuns as testRunsTheFirstWay;
                testRuns as testRunsTheSecondWay;
            }
        }
        PHP_WRAP);

        self::assertSame('tests/TwiceTest.php:8 intakt.testMethodSentence Test method Intakt\Sample\TwiceTest::testRuns()'.self::FINDING, $this->ruleFindingsIn($sandbox));
    }

    public function testAnOriginalMadePrivateBesideAnAliasWithoutModifierIsHiddenWhileTheAliasStaysPublic(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write('src/HiddenOriginalChecks.php', "<?php\n\nnamespace Intakt\\Sample;\n\ntrait HiddenOriginalChecks { public function testRuns(): void {} }\n");
        $sandbox->write('tests/HiddenOriginalTest.php', <<<'PHP_WRAP'
        <?php
        
        namespace Intakt\Sample;
        
        final class HiddenOriginalTest extends \PHPUnit\Framework\TestCase
        {
            use HiddenOriginalChecks {
                testRuns as private;
                testRuns as testRunsAgain;
            }
        }
        PHP_WRAP);

        self::assertSame('tests/HiddenOriginalTest.php:9 intakt.testMethodSentence Test method Intakt\Sample\HiddenOriginalTest::testRunsAgain()'.self::FINDING, $this->ruleFindingsIn($sandbox));
    }

    // The cases of ContractArrayTypeRuleTest's trait visibility, because both gates compose trait methods through TraitCompositionRules and PHP 8.5's reflection gives these answers; each finding is written as its line and trait.
    /**
     * @param list<string> $reported
     */
    #[TestWith(['use ModifierChecks { testRuns as public testTheAliasRunsToo; testRuns as final; }', ['5 ModifierChecks']], 'a modifier that is no visibility')]
    #[TestWith(['use GuardedModifierChecks { testRuns as public testTheAliasRunsToo; testRuns as public; testRuns as final; }', []], 'a modifier without a visibility after one, which PHP applies to the original')]
    #[TestWith(['use GuardedModifierChecks { testRuns as public testTheAliasRunsToo; testRuns as final; testRuns as public; }', ['6 GuardedModifierChecks']], 'the same two in the other order')]
    #[TestWith(['use ModifierChecks { testRuns as public testTheAliasRunsToo; testRuns as protected; testRuns as final; }', ['5 ModifierChecks']], 'the same with a public original')]
    #[TestWith(['use ModifierChecks { testRuns as public testTheAliasRunsToo; testRuns as final; testRuns as protected; }', []], 'the same with a public original in the other order')]
    #[TestWith(['use WantedModifierChecks, ModifierChecks { ModifierChecks::testRuns as public testTheAliasRunsToo; }', ['5 ModifierChecks']], 'an abstract method another trait implements')]
    #[TestWith(['use ModifierChecks, WantedModifierChecks { ModifierChecks::testRuns as public testTheAliasRunsToo; }', ['5 ModifierChecks']], 'the same traits in the other order')]
    #[TestWith(['use WantedModifierChecks, ModifierChecks { WantedModifierChecks::testRuns as public testTheAliasRunsToo; } public function testTheAliasRunsToo(): void {}', ['5 ModifierChecks']], 'an alias of the abstract method, which the class implements')]
    #[TestWith(['use ModifierChecks, WantedModifierChecks { WantedModifierChecks::testRuns as public testTheAliasRunsToo; } public function testTheAliasRunsToo(): void {}', ['5 ModifierChecks']], 'the same alias in the other order')]
    public function testATraitTestMethodRunsUnderTheVisibilityPhpComposesForIt(string $use, array $reported): void
    {
        // because PHP keeps a class for the whole process, each case declares its classes in a namespace of its own
        $namespace = 'Intakt\Sample\Case'.hash('crc32b', $use);
        $sandbox = $this->emptySandbox();
        $sandbox->write('tests/ModifierChecks.php', "<?php\n\nnamespace {$namespace};\n\ntrait ModifierChecks { public function testRuns(): void {} }\ntrait GuardedModifierChecks { protected function testRuns(): void {} }\ntrait WantedModifierChecks { abstract public function testRuns(): void; }\n");
        $sandbox->write('tests/ModifierTest.php', "<?php\n\nnamespace {$namespace};\n\nfinal class ModifierTest extends \\PHPUnit\\Framework\\TestCase { ".$use." }\n");

        foreach (['ModifierChecks', 'ModifierTest'] as $file) {
            require_once $sandbox->root.'/tests/'.$file.'.php';
        }

        $findings = array_values(array_filter(explode("\n", $this->ruleFindingsIn($sandbox)), static fn (string $finding): bool => '' !== $finding));
        self::assertSame(array_map(static fn (string $finding): string => 'tests/ModifierChecks.php:'.strtok($finding, ' ').' intakt.testMethodSentence Test method '.$namespace.'\\'.substr($finding, 2).'::testRuns()'.self::FINDING, $reported), $findings);
        self::assertSame(new ReflectionMethod($namespace.'\ModifierTest', 'testRuns')->isPublic(), [] !== $findings, 'PHP runs testRuns() as a test exactly when it is reported.');
    }

    public function testAShortAliasOfAWrapperTraitThatTheTestClassMakesPrivatePassesStaticAnalysis(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write('tests/PrivateWrapper.php', <<<'PHP_WRAP'
        <?php
        
        namespace Intakt\Sample;
        
        trait PrivateWrapperChecks { public function helper(): void {} }
        trait PrivateWrapper { use PrivateWrapperChecks { helper as testGo; } }
        
        final class PrivateWrapperTest extends \PHPUnit\Framework\TestCase
        {
            use PrivateWrapper { testGo as private; }
        }
        PHP_WRAP);

        self::assertSame('', $this->ruleFindingsIn($sandbox));
    }

    public function testOnlyTheSelectedWrapperIsReportedWhenBothWrappersAliasTheSameMethod(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write('tests/SelectedTest.php', <<<'PHP_WRAP'
        <?php

        namespace Intakt\Sample;

        trait Shared { public function helper(): void {} }
        trait Left { use Shared { helper as testGo; } }
        trait Right { use Shared { helper as testGo; } }

        final class SelectedTest extends \PHPUnit\Framework\TestCase
        {
            use Left, Right { Right::testGo insteadof Left; }
        }
        PHP_WRAP);

        self::assertSame('tests/SelectedTest.php:7 intakt.testMethodSentence Test method Intakt\Sample\Right::testGo()'.self::FINDING, $this->ruleFindingsIn($sandbox));
    }

    public function testOnlyTheSelectedWrapperIsReportedWhenTheAliasedMethodsShareALine(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write('tests/SameLineWrappersTest.php', <<<'PHP_WRAP'
        <?php

        namespace Intakt\Sample;

        trait Other { public function doFirst(): void {} public function doSecond(): void {} }
        trait WrapFirst { use Other { doFirst as testDo; } }
        trait WrapSecond { use Other { doSecond as testDo; } }

        final class SameLineWrappersTest extends \PHPUnit\Framework\TestCase
        {
            use WrapFirst, WrapSecond { WrapSecond::testDo insteadof WrapFirst; }
        }
        PHP_WRAP);

        self::assertSame('tests/SameLineWrappersTest.php:7 intakt.testMethodSentence Test method Intakt\Sample\WrapSecond::testDo()'.self::FINDING, $this->ruleFindingsIn($sandbox));
    }

    public function testOnlyTheWrapperThatAWrapperOfWrappersSelectsIsReported(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write('tests/MiddleTest.php', <<<'PHP_WRAP'
        <?php

        namespace Intakt\Sample;

        trait Deep { public function helper(): void {} }
        trait DeepLeft { use Deep { helper as testGo; } }
        trait DeepRight { use Deep { helper as testGo; } }
        trait Middle { use DeepLeft, DeepRight { DeepLeft::testGo insteadof DeepRight; } }

        final class MiddleTest extends \PHPUnit\Framework\TestCase
        {
            use Middle;
        }
        PHP_WRAP);

        self::assertSame('tests/MiddleTest.php:6 intakt.testMethodSentence Test method Intakt\Sample\DeepLeft::testGo()'.self::FINDING, $this->ruleFindingsIn($sandbox));
    }

    public function testTheOriginalNameOfAnAliasInAWrapperThatInsteadofExcludesIsNotReported(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write('src/RouteChecks.php', "<?php\n\nnamespace Intakt\\Sample;\n\ntrait RouteChecks { public function testRuns(): void {} }\n");
        $sandbox->write('tests/RouteTest.php', <<<'PHP_WRAP'
        <?php

        namespace Intakt\Sample;

        trait RouteLeft { use RouteChecks { testRuns as testTheLeftCheckRuns; } }
        trait RouteRight { use RouteChecks; }

        final class RouteTest extends \PHPUnit\Framework\TestCase
        {
            use RouteLeft, RouteRight { RouteRight::testRuns insteadof RouteLeft; }
        }

        final class RouteLeftTest extends \PHPUnit\Framework\TestCase
        {
            use RouteLeft;
        }
        PHP_WRAP);

        self::assertSame('tests/RouteTest.php:5 intakt.testMethodSentence Test method Intakt\Sample\RouteLeft::testRuns()'.self::FINDING, $this->ruleFindingsIn($sandbox));
    }

    public function testAPublicAliasInAWrapperThatAlsoHidesTheOriginalIsReported(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write('tests/WrapHide.php', <<<'PHP_WRAP'
        <?php

        namespace Intakt\Sample;

        trait HideChecks { public function helper(): void {} }
        trait HideWrapper { use HideChecks { helper as private; helper as testGo; } }

        final class HideWrapperTest extends \PHPUnit\Framework\TestCase
        {
            use HideWrapper;
        }
        PHP_WRAP);

        self::assertSame('tests/WrapHide.php:6 intakt.testMethodSentence Test method Intakt\Sample\HideWrapper::testGo()'.self::FINDING, $this->ruleFindingsIn($sandbox));
    }

    public function testAWrapperAliasThatTheTestClassHidesAndRenamesInOneBlockPassesStaticAnalysis(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write('tests/HiddenAtUseTest.php', <<<'PHP_WRAP'
        <?php

        namespace Intakt\Sample;

        trait HiddenAtUseChecks { public function helper(): void {} }
        trait HiddenAtUseWrapper { use HiddenAtUseChecks { helper as testGo; } }

        final class HiddenAtUseTest extends \PHPUnit\Framework\TestCase
        {
            use HiddenAtUseWrapper { testGo as private; testGo as testTheCheckRuns; }
        }
        PHP_WRAP);

        self::assertSame('', $this->ruleFindingsIn($sandbox));
    }

    public function testAPrivateWrapperAliasThatTheTestClassMakesPublicIsReportedAtTheAliasInTheWrapper(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write('tests/WidenedTest.php', <<<'PHP_WRAP'
        <?php

        namespace Intakt\Sample;

        trait WidenedChecks { public function helper(): void {} }
        trait WidenedWrapper { use WidenedChecks { helper as private testNo; } }

        final class WidenedTest extends \PHPUnit\Framework\TestCase
        {
            use WidenedWrapper { testNo as public; }
        }
        PHP_WRAP);

        self::assertSame('tests/WidenedTest.php:6 intakt.testMethodSentence Test method Intakt\Sample\WidenedWrapper::testNo()'.self::FINDING, $this->ruleFindingsIn($sandbox));
    }

    public function testAWrapperAliasThatTheTestClassRenamesAgainIsReportedOnceUnderTheWrapper(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write('tests/RenamedTest.php', <<<'PHP_WRAP'
        <?php

        namespace Intakt\Sample;

        trait RenamedChecks { public function helper(): void {} }
        trait RenamedWrapper { use RenamedChecks { helper as testGo; } }

        final class RenamedTest extends \PHPUnit\Framework\TestCase
        {
            use RenamedWrapper { testGo as testTheCheckRuns; }
        }
        PHP_WRAP);

        self::assertSame('tests/RenamedTest.php:6 intakt.testMethodSentence Test method Intakt\Sample\RenamedWrapper::testGo()'.self::FINDING, $this->ruleFindingsIn($sandbox));
    }

    public function testATraitTestMethodAliasedInTwoUseStatementsIsReportedOnceInTheTrait(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write('tests/TwoStatementsTest.php', <<<'PHP_WRAP'
        <?php

        namespace Intakt\Sample;

        trait TwoStatementsChecks { public function testDo(): void {} }

        final class TwoStatementsTest extends \PHPUnit\Framework\TestCase
        {
            use TwoStatementsChecks { testDo as testTheFirstThing; }
            use TwoStatementsChecks { testDo as testTheSecondThing; }
        }
        PHP_WRAP);

        self::assertSame('tests/TwoStatementsTest.php:5 intakt.testMethodSentence Test method Intakt\Sample\TwoStatementsChecks::testDo()'.self::FINDING, $this->ruleFindingsIn($sandbox));
    }

    public function testAStillRunOriginalOfATraitThatIsNotAnalyzedIsReportedOnTheTraitsOwnLine(): void
    {
        $sandbox = $this->emptySandbox();
        // because the gate excludes its fixtures folder, a trait there stands for a file a changed-files run leaves out
        $sandbox->write('tests/Gates/Fixtures/PartialChecks.php', "<?php\n\nnamespace Intakt\\Sample;\n\ntrait PartialChecks\n{\n    public function testGo(): void {}\n}\n");
        $sandbox->write('tests/PartialTest.php', <<<'PHP_WRAP'
        <?php

        namespace Intakt\Sample;

        final class PartialTest extends \PHPUnit\Framework\TestCase
        {


            use PartialChecks { testGo as testTheCheckRuns; }
        }
        PHP_WRAP);
        // because the analysis finds a class it does not analyze only once PHP has loaded it
        require_once $sandbox->root.'/tests/Gates/Fixtures/PartialChecks.php';

        self::assertSame('tests/Gates/Fixtures/PartialChecks.php:7 intakt.testMethodSentence Test method Intakt\Sample\PartialChecks::testGo()'.self::FINDING, $this->ruleFindingsIn($sandbox));
    }

    public function testAShortAliasThroughAWrapperTraitThatIsNotAnalyzedIsReportedAtTheAliasInTheTestClass(): void
    {
        $sandbox = $this->emptySandbox();
        // because the gate excludes its fixtures folder, a wrapper there stands for an unchanged file a changed-files run leaves out
        $sandbox->write('tests/Gates/Fixtures/UnanalyzedWrapper.php', "<?php\n\nnamespace Intakt\\Sample;\n\ntrait UnanalyzedLeaf { public function verify(): void {} }\ntrait UnanalyzedWrapper { use UnanalyzedLeaf; }\n");
        $sandbox->write('tests/WrappedTest.php', <<<'PHP_WRAP'
        <?php

        namespace Intakt\Sample;

        final class WrappedTest extends \PHPUnit\Framework\TestCase
        {
            use UnanalyzedWrapper { verify as testGo; }
        }
        PHP_WRAP);
        // because the analysis finds a class it does not analyze only once PHP has loaded it
        require_once $sandbox->root.'/tests/Gates/Fixtures/UnanalyzedWrapper.php';

        self::assertSame('tests/WrappedTest.php:7 intakt.testMethodSentence Test method Intakt\Sample\WrappedTest::testGo()'.self::FINDING, $this->ruleFindingsIn($sandbox));
    }

    public function testTwoAliasUseBlocksOnOneLineAreBothComposed(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write('tests/TwoUsesTest.php', <<<'PHP_WRAP'
        <?php

        namespace Intakt\Sample;

        trait TwoUsesChecks { public function verify(): void {} }

        final class TwoUsesTest extends \PHPUnit\Framework\TestCase
        {
            use TwoUsesChecks { verify as testGo; } use TwoUsesChecks { verify as testTheCheckRuns; }
        }
        PHP_WRAP);

        self::assertSame('tests/TwoUsesTest.php:9 intakt.testMethodSentence Test method Intakt\Sample\TwoUsesTest::testGo()'.self::FINDING, $this->ruleFindingsIn($sandbox));
    }

    public function testATestMethodTheClassHidesDoesNotMakeAShortPublicAliasAProvider(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write('tests/HiddenConsumerTest.php', <<<'PHP_WRAP'
        <?php

        namespace Intakt\Sample;

        use PHPUnit\Framework\Attributes\DataProvider;

        trait HiddenConsumerChecks
        {
            #[DataProvider('testData')]
            public function testItUsesRows(int $row): void {}

            public static function rows(): array { return [[1]]; }
        }

        final class HiddenConsumerTest extends \PHPUnit\Framework\TestCase
        {
            use HiddenConsumerChecks {
                testItUsesRows as private;
                testItUsesRows as consume;
                rows as testData;
            }
        }
        PHP_WRAP);

        self::assertSame('tests/HiddenConsumerTest.php:20 intakt.testMethodSentence Test method Intakt\Sample\HiddenConsumerTest::testData()'.self::FINDING, $this->ruleFindingsIn($sandbox));
    }

    public function testATestMethodAnotherClassHidesDoesNotMakeAShortPublicAliasAnExternalProvider(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write('tests/ExternalConsumerTest.php', <<<'PHP_WRAP'
        <?php

        namespace Intakt\Sample;

        use PHPUnit\Framework\Attributes\DataProviderExternal;

        trait ExternalRowSource
        {
            public static function rows(): array { return [[1]]; }
        }

        trait ExternalConsumerChecks
        {
            #[DataProviderExternal(ExternalTargetTest::class, 'testData')]
            public function testItUsesRows(int $row): void {}
        }

        final class ExternalTargetTest extends \PHPUnit\Framework\TestCase
        {
            use ExternalRowSource { rows as testData; }
        }

        final class ExternalConsumerTest extends \PHPUnit\Framework\TestCase
        {
            use ExternalConsumerChecks {
                testItUsesRows as private;
                testItUsesRows as consume;
            }
        }
        PHP_WRAP);

        self::assertStringContainsString('tests/ExternalConsumerTest.php:20 intakt.testMethodSentence Test method Intakt\Sample\ExternalTargetTest::testData()', $this->ruleFindingsIn($sandbox));
    }

    public function testAPublicAliasOfAHiddenTraitTestMakesTheProviderItNamesExempt(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write('tests/PublicConsumerTest.php', <<<'PHP_WRAP'
        <?php

        namespace Intakt\Sample;

        use PHPUnit\Framework\Attributes\DataProvider;

        trait PublicConsumerChecks
        {
            #[DataProvider('testData')]
            public function consume(int $row): void {}

            public static function rows(): array { return [[1]]; }
        }

        final class PublicConsumerTest extends \PHPUnit\Framework\TestCase
        {
            use PublicConsumerChecks {
                consume as private;
                consume as testItUsesRows;
                rows as testData;
            }
        }
        PHP_WRAP);

        self::assertStringNotContainsString('PublicConsumerTest::testData()', $this->ruleFindingsIn($sandbox));
    }

    public function testAStillRunOriginalThatASourceWrapperAliasedIsReportedAtTheAliasInTheTestClass(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write('src/OriginalChecks.php', <<<'PHP_WRAP'
        <?php

        namespace Intakt\Sample;

        trait OriginalChecks { public function testGo(): void {} }
        trait OriginalWrapper { use OriginalChecks { testGo as testTheWrapperCheckRuns; } }
        PHP_WRAP);
        $sandbox->write('tests/OriginalCheckTest.php', <<<'PHP_WRAP'
        <?php

        namespace Intakt\Sample;

        final class OriginalCheckTest extends \PHPUnit\Framework\TestCase
        {
            use OriginalWrapper { testGo as testTheClassCheckRuns; }
        }
        PHP_WRAP);

        self::assertSame('tests/OriginalCheckTest.php:7 intakt.testMethodSentence Test method Intakt\Sample\OriginalCheckTest::testGo()'.self::FINDING, $this->ruleFindingsIn($sandbox));
    }

    public function testATestMethodAnAbstractParentHidesDoesNotMakeAShortPublicAliasAnExternalProvider(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write('tests/InheritedConsumerTest.php', <<<'PHP_WRAP'
        <?php

        namespace Intakt\Sample;

        use PHPUnit\Framework\Attributes\DataProviderExternal;

        trait InheritedRowSource { public static function rows(): array { return [[1]]; } }

        final class InheritedTargetTest extends \PHPUnit\Framework\TestCase { use InheritedRowSource { rows as testData; } }

        trait InheritedConsumerChecks
        {
            #[DataProviderExternal(InheritedTargetTest::class, 'testData')]
            public function testItUsesRows(int $row): void {}
        }

        abstract class AbstractInheritedConsumer extends \PHPUnit\Framework\TestCase
        {
            use InheritedConsumerChecks { testItUsesRows as private; testItUsesRows as consume; }
        }

        final class InheritedConsumerTest extends AbstractInheritedConsumer {}
        PHP_WRAP);

        self::assertStringContainsString('tests/InheritedConsumerTest.php:9 intakt.testMethodSentence Test method Intakt\Sample\InheritedTargetTest::testData()', $this->ruleFindingsIn($sandbox));
    }

    public function testAPublicAliasOfAWrapperThatIsNotAnalyzedStaysPublicWhenTheWrapperHidesTheOriginal(): void
    {
        $sandbox = $this->emptySandbox();
        // because the gate excludes its fixtures folder, a wrapper there stands for an unchanged file a changed-files run leaves out
        $sandbox->write('tests/Gates/Fixtures/HidingWrapper.php', "<?php\n\nnamespace Intakt\\Sample;\n\ntrait HidingLeaf { public function helper(): void {} }\ntrait HidingWrapper { use HidingLeaf { helper as private; helper as verify; } }\n");
        $sandbox->write('tests/HidingWrapperTest.php', <<<'PHP_WRAP'
        <?php

        namespace Intakt\Sample;

        final class HidingWrapperTest extends \PHPUnit\Framework\TestCase
        {
            use HidingWrapper { verify as testGo; }
        }
        PHP_WRAP);
        // because the analysis finds a class it does not analyze only once PHP has loaded it
        require_once $sandbox->root.'/tests/Gates/Fixtures/HidingWrapper.php';

        self::assertSame('tests/HidingWrapperTest.php:7 intakt.testMethodSentence Test method Intakt\Sample\HidingWrapperTest::testGo()'.self::FINDING, $this->ruleFindingsIn($sandbox));
    }

    public function testAnAliasOfANameAWrapperThatIsNotAnalyzedHidesStaysHidden(): void
    {
        $sandbox = $this->emptySandbox();
        // because the gate excludes its fixtures folder, a wrapper there stands for an unchanged file a changed-files run leaves out
        $sandbox->write('tests/Gates/Fixtures/ConcealingWrapper.php', "<?php\n\nnamespace Intakt\\Sample;\n\ntrait ConcealingLeaf { public function testGo(): void {} }\ntrait ConcealingWrapper { use ConcealingLeaf { testGo as private; testGo as helper; } }\n");
        $sandbox->write('tests/ConcealingWrapperTest.php', <<<'PHP_WRAP'
        <?php

        namespace Intakt\Sample;

        final class ConcealingWrapperTest extends \PHPUnit\Framework\TestCase
        {
            use ConcealingWrapper { testGo as testIt; }
        }
        PHP_WRAP);
        // because the analysis finds a class it does not analyze only once PHP has loaded it
        require_once $sandbox->root.'/tests/Gates/Fixtures/ConcealingWrapper.php';

        self::assertSame('', $this->ruleFindingsIn($sandbox));
    }

    public function testAnAliasOfAWrapperThatIsNotAnalyzedKeepsTheVisibilityOfTheMethodInsteadofSelects(): void
    {
        $sandbox = $this->emptySandbox();
        // because the gate excludes its fixtures folder, a wrapper there stands for an unchanged file a changed-files run leaves out
        $sandbox->write('tests/Gates/Fixtures/SelectingWrapper.php', "<?php\n\nnamespace Intakt\\Sample;\n\ntrait SelectingLeft { protected function verify(): void {} }\ntrait SelectingRight { public function verify(): void {} }\ntrait SelectingWrapper { use SelectingLeft, SelectingRight { SelectingRight::verify insteadof SelectingLeft; } }\n");
        $sandbox->write('tests/SelectingWrapperTest.php', <<<'PHP_WRAP'
        <?php

        namespace Intakt\Sample;

        final class SelectingWrapperTest extends \PHPUnit\Framework\TestCase
        {
            use SelectingWrapper { verify as testGo; }
        }
        PHP_WRAP);
        // because the analysis finds a class it does not analyze only once PHP has loaded it
        require_once $sandbox->root.'/tests/Gates/Fixtures/SelectingWrapper.php';

        self::assertSame('tests/SelectingWrapperTest.php:7 intakt.testMethodSentence Test method Intakt\Sample\SelectingWrapperTest::testGo()'.self::FINDING, $this->ruleFindingsIn($sandbox));
    }

    public function testAnAliasOfAWrapperThatIsNotAnalyzedStaysHiddenWhenInsteadofSelectsTheProtectedMethod(): void
    {
        $sandbox = $this->emptySandbox();
        // because the gate excludes its fixtures folder, a wrapper there stands for an unchanged file a changed-files run leaves out
        $sandbox->write('tests/Gates/Fixtures/ShieldingWrapper.php', "<?php\n\nnamespace Intakt\\Sample;\n\ntrait ShieldingLeft { public function verify(): void {} }\ntrait ShieldingRight { protected function verify(): void {} }\ntrait ShieldingWrapper { use ShieldingLeft, ShieldingRight { ShieldingRight::verify insteadof ShieldingLeft; } }\n");
        $sandbox->write('tests/ShieldingWrapperTest.php', <<<'PHP_WRAP'
        <?php

        namespace Intakt\Sample;

        final class ShieldingWrapperTest extends \PHPUnit\Framework\TestCase
        {
            use ShieldingWrapper { verify as testGo; }
        }
        PHP_WRAP);
        // because the analysis finds a class it does not analyze only once PHP has loaded it
        require_once $sandbox->root.'/tests/Gates/Fixtures/ShieldingWrapper.php';

        self::assertSame('', $this->ruleFindingsIn($sandbox));
    }

    public function testAnAliasOfAWrapperThatIsNotAnalyzedStaysPublicWhenTheWrapperHidesTheMethodInsteadofExcludes(): void
    {
        $sandbox = $this->emptySandbox();
        // because the gate excludes its fixtures folder, a wrapper there stands for an unchanged file a changed-files run leaves out
        $sandbox->write('tests/Gates/Fixtures/ExcludedHiding.php', "<?php\n\nnamespace Intakt\\Sample;\n\ntrait ExcludedLeft { public function verify(): void {} }\ntrait ExcludedRight { public function verify(): void {} }\ntrait ExcludedHidingWrapper { use ExcludedLeft, ExcludedRight { ExcludedRight::verify insteadof ExcludedLeft; ExcludedLeft::verify as private; } }\n");
        $sandbox->write('tests/ExcludedHidingTest.php', <<<'PHP_WRAP'
        <?php

        namespace Intakt\Sample;

        final class ExcludedHidingTest extends \PHPUnit\Framework\TestCase
        {
            use ExcludedHidingWrapper { verify as testGo; }
        }
        PHP_WRAP);
        // because the analysis finds a class it does not analyze only once PHP has loaded it
        require_once $sandbox->root.'/tests/Gates/Fixtures/ExcludedHiding.php';
        require_once $sandbox->root.'/tests/ExcludedHidingTest.php';

        self::assertTrue(new ReflectionMethod('Intakt\Sample\ExcludedHidingTest', 'testGo')->isPublic());
        self::assertSame('tests/ExcludedHidingTest.php:7 intakt.testMethodSentence Test method Intakt\Sample\ExcludedHidingTest::testGo()'.self::FINDING, $this->ruleFindingsIn($sandbox));
    }

    public function testAnAliasOfAWrapperThatIsNotAnalyzedStaysHiddenWhenTheWrapperHidesTheMethodInsteadofSelects(): void
    {
        $sandbox = $this->emptySandbox();
        // because the gate excludes its fixtures folder, a wrapper there stands for an unchanged file a changed-files run leaves out
        $sandbox->write('tests/Gates/Fixtures/SelectedHiding.php', "<?php\n\nnamespace Intakt\\Sample;\n\ntrait SelectedLeft { public function verify(): void {} }\ntrait SelectedRight { public function verify(): void {} }\ntrait SelectedHidingWrapper { use SelectedLeft, SelectedRight { SelectedRight::verify insteadof SelectedLeft; \\Intakt\\Sample\\SELECTEDRIGHT::verify as private; } }\n");
        $sandbox->write('tests/SelectedHidingTest.php', <<<'PHP_WRAP'
        <?php

        namespace Intakt\Sample;

        final class SelectedHidingTest extends \PHPUnit\Framework\TestCase
        {
            use SelectedHidingWrapper { verify as testGo; }
        }
        PHP_WRAP);
        // because the analysis finds a class it does not analyze only once PHP has loaded it
        require_once $sandbox->root.'/tests/Gates/Fixtures/SelectedHiding.php';
        require_once $sandbox->root.'/tests/SelectedHidingTest.php';

        self::assertFalse(new ReflectionMethod('Intakt\Sample\SelectedHidingTest', 'testGo')->isPublic());
        self::assertSame('', $this->ruleFindingsIn($sandbox));
    }

    public function testAShortPublicAliasThroughTwoWrappersThatAreNotAnalyzedIsReported(): void
    {
        $sandbox = $this->emptySandbox();
        // because the gate excludes its fixtures folder, wrappers there stand for unchanged files a changed-files run leaves out
        $sandbox->write('tests/Gates/Fixtures/NestedWrappers.php', "<?php\n\nnamespace Intakt\\Sample;\n\ntrait NestedLeaf { public function helper(): void {} }\ntrait NestedInner { use NestedLeaf { helper as private; helper as verify; } }\ntrait NestedOuter { use NestedInner; }\n");
        $sandbox->write('tests/NestedWrappersTest.php', <<<'PHP_WRAP'
        <?php

        namespace Intakt\Sample;

        final class NestedWrappersTest extends \PHPUnit\Framework\TestCase
        {
            use NestedOuter { verify as testGo; }
        }
        PHP_WRAP);
        // because the analysis finds a class it does not analyze only once PHP has loaded it
        require_once $sandbox->root.'/tests/Gates/Fixtures/NestedWrappers.php';
        require_once $sandbox->root.'/tests/NestedWrappersTest.php';

        self::assertTrue(new ReflectionMethod('Intakt\Sample\NestedWrappersTest', 'testGo')->isPublic());
        self::assertSame('tests/NestedWrappersTest.php:7 intakt.testMethodSentence Test method Intakt\Sample\NestedWrappersTest::testGo()'.self::FINDING, $this->ruleFindingsIn($sandbox));
    }

    public function testAShortPublicProviderAliasIsReportedWhenASubclassThatDoesNotReferenceItRunsIt(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write('tests/ProviderAliasTest.php', <<<'PHP_WRAP'
        <?php

        namespace Intakt\Sample;

        trait ProviderAliasRows { public static function rows(): array { return [[1]]; } }

        abstract class ProviderAliasBase extends \PHPUnit\Framework\TestCase
        {
            use ProviderAliasRows { rows as private; rows as testData; }
        }

        final class ProviderAliasConsumerTest extends ProviderAliasBase
        {
            #[\PHPUnit\Framework\Attributes\DataProvider('testData')]
            public function testItAcceptsRows(int $row): void {}
        }

        final class ProviderAliasNonConsumerTest extends ProviderAliasBase {}
        PHP_WRAP);

        self::assertStringContainsString('tests/ProviderAliasTest.php:9 intakt.testMethodSentence Test method Intakt\Sample\ProviderAliasBase::testData()', $this->ruleFindingsIn($sandbox));
    }

    public function testAShortOriginalStillExposedBesideAnAliasTheClassOverridesIsReportedAtTheAlias(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write('src/OverriddenChecks.php', "<?php\n\nnamespace Intakt\\Sample;\n\ntrait OverriddenChecks { public function testRuns(): void {} }\n");
        $sandbox->write('tests/AliasCase.php', <<<'PHP_WRAP'
        <?php

        namespace Intakt\Sample;

        final class AliasCase extends \PHPUnit\Framework\TestCase
        {
            use OverriddenChecks { testRuns as testTheChecksRun; }

            public function testTheChecksRun(): void {}
        }
        PHP_WRAP);

        self::assertSame('tests/AliasCase.php:7 intakt.testMethodSentence Test method Intakt\Sample\AliasCase::testRuns()'.self::FINDING, $this->ruleFindingsIn($sandbox));
    }

    public function testAShortMethodTheClassDeclaresUnderAnAliasNameIsReportedWhereItIsDeclaredBesideTheOriginalAtTheAlias(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write('src/OverriddenChecks.php', "<?php\n\nnamespace Intakt\\Sample;\n\ntrait OverriddenChecks { public function testRuns(): void {} }\n");
        $sandbox->write('tests/AliasCase.php', <<<'PHP_WRAP'
        <?php

        namespace Intakt\Sample;

        final class AliasCase extends \PHPUnit\Framework\TestCase
        {
            use OverriddenChecks { testRuns as testGo; }

            public function testGo(): void {}
        }
        PHP_WRAP);

        self::assertSame(
            'tests/AliasCase.php:9 intakt.testMethodSentence Test method Intakt\Sample\AliasCase::testGo()'.self::FINDING."\n"
            .'tests/AliasCase.php:7 intakt.testMethodSentence Test method Intakt\Sample\AliasCase::testRuns()'.self::FINDING,
            $this->ruleFindingsIn($sandbox),
        );
    }

    public function testAnAbstractTraitMethodDoesNotHideTheConcreteTestMethodAnotherTraitBrings(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write('src/SlotChecks.php', "<?php\n\nnamespace Intakt\\Sample;\n\ntrait Required { abstract public function testRuns(): void; }\ntrait Provided { public function testRuns(): void {} }\n");
        $sandbox->write('tests/AliasCase.php', <<<'PHP_WRAP'
        <?php

        namespace Intakt\Sample;

        final class AliasCase extends \PHPUnit\Framework\TestCase
        {
            use Required, Provided { Provided::testRuns as testTheChecksRun; }
        }
        PHP_WRAP);

        self::assertSame('tests/AliasCase.php:7 intakt.testMethodSentence Test method Intakt\Sample\AliasCase::testRuns()'.self::FINDING, $this->ruleFindingsIn($sandbox));
    }

    public function testAConcreteTraitMethodKeepsItsVisibilityWhenAnAbstractOneComesFirst(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write('src/SlotChecks.php', "<?php\n\nnamespace Intakt\\Sample;\n\ntrait Required { abstract public function testRuns(): void; }\ntrait Provided { protected function testRuns(): void {} }\n");
        $sandbox->write('tests/AliasCase.php', <<<'PHP_WRAP'
        <?php

        namespace Intakt\Sample;

        final class AliasCase extends \PHPUnit\Framework\TestCase
        {
            use Required, Provided { Provided::testRuns as testTheChecksRun; }
        }
        PHP_WRAP);

        self::assertSame('', $this->ruleFindingsIn($sandbox));
    }

    public function testAnAbstractTraitMethodThatComesSecondDoesNotTakeTheNameFromTheConcreteOne(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write('src/SlotChecks.php', "<?php\n\nnamespace Intakt\\Sample;\n\ntrait Required { abstract protected function testRuns(): void; }\ntrait Provided { public function testRuns(): void {} }\n");
        $sandbox->write('tests/AliasCase.php', <<<'PHP_WRAP'
        <?php

        namespace Intakt\Sample;

        final class AliasCase extends \PHPUnit\Framework\TestCase
        {
            use Provided, Required { Provided::testRuns as testTheChecksRun; }
        }
        PHP_WRAP);

        self::assertSame('tests/AliasCase.php:7 intakt.testMethodSentence Test method Intakt\Sample\AliasCase::testRuns()'.self::FINDING, $this->ruleFindingsIn($sandbox));
    }

    public function testOnlyTheClassesOwnMethodIsReportedBesideAnAliasOfTheAbstractOneInsteadofExcludesAndPhpKeeps(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write('src/ExcludedSlots.php', "<?php\n\nnamespace Intakt\\Sample;\n\ntrait WantedSlot { abstract public function testRuns(): void; }\ntrait HeldSlot { abstract protected function testRuns(): void; }\ntrait ExcludedSlotWrapper { use WantedSlot, HeldSlot { WantedSlot::testRuns insteadof HeldSlot; HeldSlot::testRuns insteadof WantedSlot; } }\n");
        $sandbox->write('tests/ExcludedSlotTest.php', "<?php\n\nnamespace Intakt\\Sample;\n\nabstract class ExcludedSlotTest extends \\PHPUnit\\Framework\\TestCase { use ExcludedSlotWrapper { testRuns as testGo; } public function testRuns(): void {} }\n");

        foreach (['src/ExcludedSlots', 'tests/ExcludedSlotTest'] as $file) {
            require_once $sandbox->root.'/'.$file.'.php';
        }

        self::assertSame('tests/ExcludedSlotTest.php:5 intakt.testMethodSentence Test method Intakt\Sample\ExcludedSlotTest::testRuns()'.self::FINDING, $this->ruleFindingsIn($sandbox));
        self::assertTrue(new ReflectionMethod('Intakt\Sample\ExcludedSlotTest', 'testGo')->isAbstract(), 'PHP keeps the method, so the alias is abstract and no test.');
    }

    public function testAConcreteMethodAnAnalyzedWrapperTakesBesideAProtectedAbstractOneIsReportedAtTheAlias(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write('src/SlotWrapper.php', "<?php\n\nnamespace Intakt\\Sample;\n\ntrait Required { abstract protected function testRuns(): void; }\ntrait Provided { public function testRuns(): void {} }\ntrait SlotWrapper { use Required, Provided; }\n");
        $sandbox->write('tests/AliasCase.php', <<<'PHP_WRAP'
        <?php

        namespace Intakt\Sample;

        final class AliasCase extends \PHPUnit\Framework\TestCase
        {
            use SlotWrapper { testRuns as testTheChecksRun; }
        }
        PHP_WRAP);

        self::assertSame('tests/AliasCase.php:7 intakt.testMethodSentence Test method Intakt\Sample\AliasCase::testRuns()'.self::FINDING, $this->ruleFindingsIn($sandbox));
    }

    public function testAConcreteMethodAWrapperThatIsNotAnalyzedTakesBesideAProtectedAbstractOneIsReported(): void
    {
        $sandbox = $this->emptySandbox();
        // because the gate excludes its fixtures folder, a wrapper there stands for an unchanged file a changed-files run leaves out
        $sandbox->write('tests/Gates/Fixtures/AbstractSlotWrapper.php', "<?php\n\nnamespace Intakt\\Sample;\n\ntrait AbstractSlotRequired { abstract protected function testRuns(): void; }\ntrait AbstractSlotProvided { public function testRuns(): void {} }\ntrait AbstractSlotWrapper { use AbstractSlotRequired, AbstractSlotProvided; }\n");
        $sandbox->write('tests/AliasCase.php', <<<'PHP_WRAP'
        <?php

        namespace Intakt\Sample;

        final class AliasCase extends \PHPUnit\Framework\TestCase
        {
            use AbstractSlotWrapper { testRuns as testTheChecksRun; }
        }
        PHP_WRAP);
        // because the analysis finds a class it does not analyze only once PHP has loaded it
        require_once $sandbox->root.'/tests/Gates/Fixtures/AbstractSlotWrapper.php';

        // because the fixtures folder lies under tests/, the still-run original is reported where its trait declares it, as for any trait under tests/
        self::assertSame('tests/Gates/Fixtures/AbstractSlotWrapper.php:6 intakt.testMethodSentence Test method Intakt\Sample\AbstractSlotProvided::testRuns()'.self::FINDING, $this->ruleFindingsIn($sandbox));
    }

    public function testAnAliasAWrapperThatIsNotAnalyzedGivesBothAProtectedAbstractAndAConcreteMethodTakesTheConcreteVisibility(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write('tests/Gates/Fixtures/AliasedSlotWrapper.php', "<?php\n\nnamespace Intakt\\Sample;\n\ntrait AliasedSlotRequired { abstract protected function testRuns(): void; }\ntrait AliasedSlotProvided { public function testRuns(): void {} }\ntrait AliasedSlotWrapper { use AliasedSlotRequired, AliasedSlotProvided { AliasedSlotRequired::testRuns as testGo; AliasedSlotProvided::testRuns as testGo; } }\n");
        $sandbox->write('tests/AliasCase.php', <<<'PHP_WRAP'
        <?php

        namespace Intakt\Sample;

        final class AliasCase extends \PHPUnit\Framework\TestCase
        {
            use AliasedSlotWrapper { testGo as testTry; }
        }
        PHP_WRAP);
        require_once $sandbox->root.'/tests/Gates/Fixtures/AliasedSlotWrapper.php';

        self::assertStringContainsString('tests/AliasCase.php:7 intakt.testMethodSentence Test method Intakt\Sample\AliasCase::testTry()'.self::FINDING, $this->ruleFindingsIn($sandbox));
    }

    public function testAPublicConcreteMethodAWrapperThatIsNotAnalyzedBringsDirectlyBeatsAProtectedAbstractAliasOfItsName(): void
    {
        $findings = $this->findingsOfSlotWrapper('DirectAfter', "trait DirectAfterRequired { abstract protected function testRuns(): void; }\ntrait DirectAfterProvided { public function testRuns(): void {} public function testGo(): void {} }\ntrait DirectAfterWrapper { use DirectAfterRequired, DirectAfterProvided { DirectAfterRequired::testRuns as protected testGo; } }\n");

        self::assertStringContainsString('tests/AliasCase.php:7 intakt.testMethodSentence Test method Intakt\Sample\AliasCase::testTry()'.self::FINDING, $findings);
    }

    public function testAPublicConcreteMethodAWrapperThatIsNotAnalyzedBringsDirectlyFirstBeatsAProtectedAbstractAliasOfItsName(): void
    {
        $findings = $this->findingsOfSlotWrapper('DirectFirst', "trait DirectFirstRequired { abstract protected function testRuns(): void; }\ntrait DirectFirstProvided { public function testGo(): void {} }\ntrait DirectFirstWrapper { use DirectFirstProvided, DirectFirstRequired { DirectFirstRequired::testRuns as protected testGo; } }\n", self::OWN_TEST_RUNS);

        self::assertStringContainsString('tests/AliasCase.php:7 intakt.testMethodSentence Test method Intakt\Sample\AliasCase::testTry()'.self::FINDING, $findings);
    }

    public function testAConcreteAliasAWrapperThatIsNotAnalyzedGivesBeatsAProtectedAbstractMethodOfItsNameBroughtDirectly(): void
    {
        $findings = $this->findingsOfSlotWrapper('AliasAfter', "trait AliasAfterRequired { abstract protected function testGo(): void; }\ntrait AliasAfterProvided { public function testRuns(): void {} }\ntrait AliasAfterWrapper { use AliasAfterRequired, AliasAfterProvided { AliasAfterProvided::testRuns as testGo; } }\n");

        self::assertStringContainsString('tests/AliasCase.php:7 intakt.testMethodSentence Test method Intakt\Sample\AliasCase::testTry()'.self::FINDING, $findings);
    }

    public function testAConcreteAliasAWrapperThatIsNotAnalyzedGivesFirstBeatsAProtectedAbstractMethodOfItsNameBroughtDirectly(): void
    {
        $findings = $this->findingsOfSlotWrapper('AliasFirst', "trait AliasFirstRequired { abstract protected function testGo(): void; }\ntrait AliasFirstProvided { public function testRuns(): void {} }\ntrait AliasFirstWrapper { use AliasFirstProvided, AliasFirstRequired { AliasFirstProvided::testRuns as testGo; } }\n");

        self::assertStringContainsString('tests/AliasCase.php:7 intakt.testMethodSentence Test method Intakt\Sample\AliasCase::testTry()'.self::FINDING, $findings);
    }

    public function testAProtectedConcreteMethodAWrapperThatIsNotAnalyzedBringsDirectlyBeatsAPublicAbstractAliasOfItsName(): void
    {
        $findings = $this->findingsOfSlotWrapper('HiddenDirect', "trait HiddenDirectRequired { abstract public function testRuns(): void; }\ntrait HiddenDirectProvided { protected function testGo(): void {} }\ntrait HiddenDirectWrapper { use HiddenDirectRequired, HiddenDirectProvided { HiddenDirectRequired::testRuns as public testGo; } }\n", self::OWN_TEST_RUNS);

        self::assertStringNotContainsString('AliasCase::testTry()', $findings);
    }

    public function testAProtectedConcreteMethodAWrapperThatIsNotAnalyzedBringsDirectlyFirstBeatsAPublicAbstractAliasOfItsName(): void
    {
        $findings = $this->findingsOfSlotWrapper('HiddenDirectFirst', "trait HiddenDirectFirstRequired { abstract public function testRuns(): void; }\ntrait HiddenDirectFirstProvided { protected function testGo(): void {} }\ntrait HiddenDirectFirstWrapper { use HiddenDirectFirstProvided, HiddenDirectFirstRequired { HiddenDirectFirstRequired::testRuns as public testGo; } }\n", self::OWN_TEST_RUNS);

        self::assertStringNotContainsString('AliasCase::testTry()', $findings);
    }

    public function testAProtectedConcreteAliasAWrapperThatIsNotAnalyzedGivesFirstBeatsAPublicAbstractMethodOfItsNameBroughtDirectly(): void
    {
        $findings = $this->findingsOfSlotWrapper('HiddenAliasFirst', "trait HiddenAliasFirstRequired { abstract public function testGo(): void; }\ntrait HiddenAliasFirstProvided { public function testRuns(): void {} }\ntrait HiddenAliasFirstWrapper { use HiddenAliasFirstProvided, HiddenAliasFirstRequired { HiddenAliasFirstProvided::testRuns as protected testGo; } }\n");

        self::assertStringNotContainsString('AliasCase::testTry()', $findings);
    }

    public function testAnAliasThatWinsTheSlotInAWrapperThatIsNotAnalyzedIsReportedAtTheAliasInTheWrapper(): void
    {
        $findings = $this->findingsOfSlotWrapper('Attributed', "trait AttributedRequired { abstract protected function testGo(): void; }\ntrait AttributedProvided { public function testRuns(): void {} }\ntrait AttributedWrapper { use AttributedRequired, AttributedProvided { AttributedProvided::testRuns as public testGo; } }\n");

        self::assertSame(
            'tests/AliasCase.php:7 intakt.testMethodSentence Test method Intakt\Sample\AliasCase::testTry()'.self::FINDING."\n"
            .'tests/Gates/Fixtures/AttributedWrapper.php:7 intakt.testMethodSentence Test method Intakt\Sample\AttributedWrapper::testGo()'.self::FINDING."\n"
            .'tests/Gates/Fixtures/AttributedWrapper.php:6 intakt.testMethodSentence Test method Intakt\Sample\AttributedProvided::testRuns()'.self::FINDING,
            $findings,
        );
    }

    public function testAnAliasInAWrapperThatAWrapperThatIsNotAnalyzedTakesIsReportedAtTheAliasInThatWrapper(): void
    {
        $findings = $this->findingsOfSlotWrapper('DeepAlias', "trait DeepAliasProvided { public function testRuns(): void {} }\ntrait DeepAliasInner { use DeepAliasProvided { testRuns as testGo; } }\ntrait DeepAliasWrapper { use DeepAliasInner; }\n");

        self::assertSame(
            'tests/AliasCase.php:7 intakt.testMethodSentence Test method Intakt\Sample\AliasCase::testTry()'.self::FINDING."\n"
            .'tests/Gates/Fixtures/DeepAliasWrapper.php:6 intakt.testMethodSentence Test method Intakt\Sample\DeepAliasInner::testGo()'.self::FINDING."\n"
            .'tests/Gates/Fixtures/DeepAliasWrapper.php:5 intakt.testMethodSentence Test method Intakt\Sample\DeepAliasProvided::testRuns()'.self::FINDING,
            $findings,
        );
    }

    public function testAWrapperThatIsNotAnalyzedIsFoundWhenItSharesItsLineWithTheTraitsItUses(): void
    {
        $sandbox = $this->emptySandbox();
        $file = 'tests/Gates/Fixtures/SharedLineWrapper.php';
        $sandbox->write($file, '<?php trait SharedLineRequired { abstract protected function testGo(): void; } trait SharedLineProvided { public function testRuns(): void {} } trait SharedLineWrapper { use SharedLineProvided, SharedLineRequired { SharedLineProvided::testRuns as public testGo; } }');
        require_once $sandbox->root.'/'.$file;
        $sandbox->write('tests/AliasCase.php', "<?php\nfinal class AliasCase extends \\PHPUnit\\Framework\\TestCase {\nuse SharedLineWrapper { testGo as testTry; }\n}");

        self::assertStringContainsString('tests/AliasCase.php:3 intakt.testMethodSentence Test method AliasCase::testTry()', $this->ruleFindingsIn($sandbox));
    }

    public function testAProtectedConcreteAliasAWrapperThatIsNotAnalyzedGivesBeatsAPublicAbstractMethodOfItsNameBroughtDirectly(): void
    {
        $findings = $this->findingsOfSlotWrapper('HiddenAlias', "trait HiddenAliasRequired { abstract public function testGo(): void; }\ntrait HiddenAliasProvided { public function testRuns(): void {} }\ntrait HiddenAliasWrapper { use HiddenAliasRequired, HiddenAliasProvided { HiddenAliasProvided::testRuns as protected testGo; } }\n");

        self::assertStringNotContainsString('AliasCase::testTry()', $findings);
    }

    public function testAShortConcreteTraitMethodUnderTestsBesideAnAbstractOneIsReportedInTheTraitThatDeclaresIt(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write('tests/SlotChecks.php', "<?php\n\nnamespace Intakt\\Sample;\n\ntrait Required { abstract protected function testRuns(): void; }\ntrait Provided { public function testRuns(): void {} }\n");
        $sandbox->write('tests/AliasCase.php', <<<'PHP_WRAP'
        <?php

        namespace Intakt\Sample;

        final class AliasCase extends \PHPUnit\Framework\TestCase
        {
            use Required, Provided;
        }
        PHP_WRAP);

        self::assertSame('tests/SlotChecks.php:6 intakt.testMethodSentence Test method Intakt\Sample\Provided::testRuns()'.self::FINDING, $this->ruleFindingsIn($sandbox));
    }

    #[DataProvider('wrappersAnalyzedAndLeftOut')]
    public function testAWrapperThatIsNotAnalyzedGivesTheFindingsOfTheSameWrapperAnalyzed(string $folder, string $class, string $case): void
    {
        // because PHP keeps a class for the whole process, each run declares its classes under names of its own
        $named = static fn (string $source): string => (string) preg_replace('/\bP(?=Required|Provided|Wrapper|Inner|::)/', $class, $source);
        [$sources, $wrapper, $adaptation, $members, $expected] = self::parityCases()[$case];
        $sandbox = $this->emptySandbox();
        $sandbox->write('src/Parity.php', "<?php\n\nnamespace Intakt\\Sample;\n\n".$named($sources));
        $sandbox->write($folder.'/Wrapper.php', "<?php\n\nnamespace Intakt\\Sample;\n\n".$named($wrapper));
        $sandbox->write('tests/ParityCase.php', "<?php\n\nnamespace Intakt\\Sample;\n\nfinal class {$class} extends \\PHPUnit\\Framework\\TestCase\n{\n    use {$named($adaptation)}\n{$members}}\n");

        foreach (['src/Parity.php', $folder.'/Wrapper.php', 'tests/ParityCase.php'] as $file) {
            require_once $sandbox->root.'/'.$file;
        }

        preg_match_all('~^(\S+) intakt\.testMethodSentence Test method Intakt\\\\Sample\\\\(\w+::(\w+))\(\)~m', str_replace($folder.'/', '', $this->ruleFindingsIn($sandbox)), $found);
        $findings = array_map(static fn (string $place, string $name): string => $place.' '.$name, $found[1], $found[2]);
        sort($findings);

        self::assertSame(array_map($named, $expected), $findings);
        self::assertTrue(array_all($found[3], static fn (string $name): bool => new ReflectionMethod('Intakt\Sample\\'.$class, $name)->isPublic()), 'PHP runs every reported name as a test.');
    }

    #[DataProvider('foldersOfATrait')]
    public function testANameOnALineOfItsOwnInAnotherFileThanTheWrapperIsReportedOnThatLine(string $folder, string $suffix): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write($folder.'/Provided.php', "<?php\ntrait OwnLineProvided{$suffix} {\n    public function\n        testGo(): void {}\n}\n");
        $sandbox->write($folder.'/Wrapper.php', "<?php\ntrait OwnLineWrapper{$suffix} { use OwnLineProvided{$suffix} { testGo as testTheCheckRuns; } }\n");
        $sandbox->write('tests/OwnLineCase.php', "<?php\nfinal class OwnLineCase{$suffix} extends \\PHPUnit\\Framework\\TestCase { use OwnLineWrapper{$suffix}; }\n");

        foreach (['Provided', 'Wrapper'] as $trait) {
            require_once $sandbox->root.'/'.$folder.'/'.$trait.'.php';
        }

        self::assertSame($folder.'/Provided.php:4 intakt.testMethodSentence Test method OwnLineProvided'.$suffix.'::testGo()'.self::FINDING, $this->ruleFindingsIn($sandbox));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function foldersOfATrait(): iterable
    {
        yield 'analyzed' => ['tests/OwnLine', 'Analyzed'];
        yield 'left out' => ['tests/Gates/Fixtures', 'LeftOut'];
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function wrappersAnalyzedAndLeftOut(): iterable
    {
        foreach (array_keys(self::parityCases()) as $number => $case) {
            yield $case.', analyzed' => ['tests/Parity', 'ParityAnalyzed'.$number, $case];
            yield $case.', left out' => ['tests/Gates/Fixtures', 'ParityLeftOut'.$number, $case];
        }
    }

    #[DataProvider('wrapperChains')]
    public function testEachWrapperThatIsNotAnalyzedIsParsedOnceHoweverManyRoutesLeadToIt(string $prefix, string $side, int $wrappers): void
    {
        $sandbox = $this->emptySandbox();
        $file = "tests/Gates/Fixtures/{$prefix}.php";
        $traits = "<?php\ntrait {$prefix}0 { public function helper(): void {} }\n";

        foreach (range(1, 6) as $level) {
            $below = $level - 1;
            $traits .= "trait {$prefix}Side{$level} { ".sprintf($side, $below)." }\ntrait {$prefix}{$level} { use {$prefix}{$below}; use {$prefix}Side{$level}; }\n";
        }

        $sandbox->write($file, $traits);
        require_once $sandbox->root.'/'.$file;
        $sandbox->write('tests/ChainCase.php', "<?php\nfinal class ChainCase extends \\PHPUnit\\Framework\\TestCase { use {$prefix}6 { helper as testGo; } }\n");

        self::assertStringContainsString('tests/ChainCase.php:2 intakt.testMethodSentence Test method ChainCase::testGo()', $this->ruleFindingsIn($sandbox));
        self::assertCount($wrappers, array_keys($this->parsedFiles, $sandbox->root.'/'.$file, true));
    }

    /**
     * @return iterable<string, array{string, string, int}>
     */
    public static function wrapperChains(): iterable
    {
        yield 'two use statements per wrapper' => ['ChainStatements', '', 1];
        yield 'two wrappers per wrapper' => ['ChainRoutes', 'use ChainRoutes%d;', 1];
    }

    public function testAFileThatDeclaresAWrapperAndTheTraitsItUsesIsParsedOnce(): void
    {
        $sandbox = $this->emptySandbox();
        $file = 'tests/Gates/Fixtures/SharedTraitFile.php';
        $sandbox->write($file, "<?php\ntrait SharedLeaf { public function testGo(): void {} }\ntrait SharedOther { public function testTry(): void {} }\ntrait SharedWrapper {\n    use SharedLeaf, SharedOther { testGo as testTheCheckRuns; testTry as testTheCheckEnds; }\n}\n");
        require_once $sandbox->root.'/'.$file;
        $sandbox->write('tests/SharedCase.php', "<?php\nfinal class SharedCase extends \\PHPUnit\\Framework\\TestCase { use SharedWrapper; }\n");

        $findings = $this->ruleFindingsIn($sandbox);

        self::assertStringContainsString("{$file}:2 intakt.testMethodSentence Test method SharedLeaf::testGo()", $findings);
        self::assertStringContainsString("{$file}:3 intakt.testMethodSentence Test method SharedOther::testTry()", $findings);
        self::assertCount(1, array_keys($this->parsedFiles, $sandbox->root.'/'.$file, true));
    }

    public function testTheMethodListOfAWrapperThatIsNotAnalyzedIsReadOnceForAllItsMethods(): void
    {
        $sandbox = $this->emptySandbox();
        $file = 'tests/Gates/Fixtures/ScanWrapper.php';
        $helpers = implode("\n", array_map(static fn (int $number): string => "public function helper{$number}(): void {}", range(1, 100)));
        $sandbox->write($file, "<?php\ntrait ScanLeaf { public function helper(): void {} }\ntrait ScanWrapper { use ScanLeaf; {$helpers} }\n");
        require_once $sandbox->root.'/'.$file;
        $sandbox->write('tests/ScanCase.php', "<?php\nfinal class ScanCase extends \\PHPUnit\\Framework\\TestCase { use ScanWrapper; }\n");

        self::assertSame('', $this->ruleFindingsIn($sandbox));
        self::assertSame(1, $this->methodListReads);
    }

    // because PHP binds an unqualified call to a function of its namespace, the sandbox counts every name the classes of that namespace compare
    #[RunInSeparateProcess]
    #[DataProvider('wrappersOfManyMethods')]
    public function testTheNamesComparedForAWrapperThatIsNotAnalyzedGrowWithItsMethodsAndNotWithTheirSquare(string $traits): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write('tests/Gates/Fixtures/Compared.php', <<<'PHP_WRAP'
        <?php

        namespace Intakt\Gates\PhpStan;

        final class Compared { public static int $names = 0; }

        function isCounted(mixed ...$names): bool { return array_any($names, static fn (mixed $name): bool => is_string($name) && 0 === \stripos($name, 'cost')); }

        function strtolower(string $name): string { Compared::$names += (int) isCounted($name); return \strtolower($name); }

        function strcasecmp(string $one, string $other): int { Compared::$names += (int) isCounted($one, $other); return \strcasecmp($one, $other); }

        function in_array(mixed $needle, array $haystack, bool $strict = false): bool { Compared::$names += isCounted($needle) ? \count($haystack) : 0; return \in_array($needle, $haystack, $strict); }

        return static fn (): int => Compared::$names;
        PHP_WRAP);
        $compared = require_once $sandbox->root.'/tests/Gates/Fixtures/Compared.php';
        $sandbox->write('tests/Gates/Fixtures/CostWrapper.php', "<?php\n".$traits);
        require_once $sandbox->root.'/tests/Gates/Fixtures/CostWrapper.php';
        $sandbox->write('tests/CostCase.php', "<?php\nfinal class CostCase extends \\PHPUnit\\Framework\\TestCase { use CostWrapper; }\n");

        self::assertSame('', $this->ruleFindingsIn($sandbox));
        self::assertIsCallable($compared);
        self::assertGreaterThan(200, $compared());
        self::assertLessThan(200 * 50, $compared());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function wrappersOfManyMethods(): iterable
    {
        $each = static fn (string $template): string => implode(' ', array_map(static fn (int $number): string => str_replace('#', (string) $number, $template), range(1, 200)));
        $leaf = 'trait CostLeaf { '.$each('public function costHelper#(): void {}')." }\n";

        yield 'methods it takes' => [$leaf.'trait CostWrapper { use CostLeaf; }'];
        yield 'methods it takes beside its own' => [$leaf.'trait CostWrapper { use CostLeaf; '.$each('public function costOwn#(): void {}').' }'];
        yield 'methods it takes under an alias' => [$leaf.'trait CostWrapper { use CostLeaf { '.$each('costHelper# as costAlias#;').' } }'];
        yield 'methods insteadof picks' => [$leaf.'trait CostOther { '.$each('public function costHelper#(): void {}')." }\ntrait CostWrapper { use CostLeaf, CostOther { ".$each('CostLeaf::costHelper# insteadof CostOther;').' } }'];
    }

    #[DataProvider('conditionalWrappers')]
    public function testAWrapperDeclaredTwiceOnOneLineKeepsTheAliasPhpExposes(string $prefix, string $source): void
    {
        $sandbox = $this->emptySandbox();
        $file = "tests/Gates/Fixtures/{$prefix}Wrapper.php";
        $sandbox->write($file, "<?php\ntrait {$prefix}Candidate { public function helper(): void {} }\n".$source);
        require_once $sandbox->root.'/'.$file;
        $sandbox->write('tests/ConditionalCase.php', "<?php\nfinal class ConditionalCase extends \\PHPUnit\\Framework\\TestCase { use {$prefix}Wrapper { testGo as testTry; } }\n");

        self::assertTrue(new ReflectionMethod($prefix.'Wrapper', 'testGo')->isPublic());
        self::assertStringContainsString('tests/ConditionalCase.php:2 intakt.testMethodSentence Test method ConditionalCase::testTry()', $this->ruleFindingsIn($sandbox));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function conditionalWrappers(): iterable
    {
        yield 'the alias in the second declaration' => ['ElseAlias', "if (false) { trait ElseAliasWrapper { use ElseAliasCandidate; } } else { trait ElseAliasWrapper { use ElseAliasCandidate { helper as testGo; } } }\n"];
        yield 'the alias in the first declaration' => ['IfAlias', "if (true) { trait IfAliasWrapper { use IfAliasCandidate { helper as testGo; } } } else { trait IfAliasWrapper { use IfAliasCandidate; } }\n"];
        yield 'a method the declaration PHP does not load hides second' => ['IfHidden', "trait IfHiddenSource { public function testGo(): void {} }\nif (true) { trait IfHiddenWrapper { use IfHiddenSource; } } else { trait IfHiddenWrapper { use IfHiddenSource { testGo as protected; } } }\n"];
        yield 'a method the declaration PHP does not load hides first' => ['ElseHidden', "trait ElseHiddenSource { public function testGo(): void {} }\nif (false) { trait ElseHiddenWrapper { use ElseHiddenSource { testGo as protected; } } } else { trait ElseHiddenWrapper { use ElseHiddenSource; } }\n"];
        yield 'another trait in the declaration PHP does not load' => ['ElseOther', "trait ElseOtherUnrelated { public function unrelated(): void {} }\nif (false) { trait ElseOtherWrapper { use ElseOtherUnrelated; } } else { trait ElseOtherWrapper { use ElseOtherCandidate { helper as testGo; } } }\n"];
        yield 'no trait in the declaration PHP does not load' => ['ElseBare', "if (false) { trait ElseBareWrapper { } } else { trait ElseBareWrapper { use ElseBareCandidate { helper as testGo; } } }\n"];
    }

    public function testAShortTestMethodOfATraitUnderSourceUsedWithoutAliasPassesStaticAnalysis(): void
    {
        $this->assertRuleAccepts('test-method-src-trait-without-alias');
    }

    public function testAShortAliasInAClassThatIsNoTestCasePassesStaticAnalysis(): void
    {
        $this->assertRuleAccepts('test-method-alias-outside-test-case');
    }

    protected function ruleFor(string $root): TestMethodSentenceRule
    {
        return new TestMethodSentenceRule($root);
    }

    /**
     * @return array<Collector<Node, mixed>>
     */
    #[Override]
    protected function getCollectors(): array
    {
        $parser = self::getContainer()->getService('defaultAnalysisParser');
        self::assertInstanceOf(Parser::class, $parser);

        $counting = self::createStub(Parser::class);
        $counting->method('parseFile')->willReturnCallback(function (string $file) use ($parser): array {
            $this->parsedFiles[] = $file;

            return array_map(fn (Node $node): Node => $node instanceof Trait_ && 'ScanWrapper' === $node->name?->toString() ? $this->countingReadsOf($node) : $node, $parser->parseFile($file));
        });

        return [new TestMethodCollector(), new TraitAliasCollector($counting), new TraitMethodLineCollector(), new TestProviderCollector(self::createReflectionProvider())];
    }

    private function countingReadsOf(Trait_ $trait): Trait_
    {
        $counting = new class($trait->name, ['stmts' => $trait->stmts], $trait->getAttributes(), function (): void {
            ++$this->methodListReads;
        }) extends Trait_ {
            /**
             * @param array{stmts: array<Node\Stmt>} $subNodes
             * @param array<string, mixed>           $attributes
             */
            public function __construct(?Identifier $name, array $subNodes, array $attributes, private readonly Closure $read)
            {
                parent::__construct($name ?? '', $subNodes, $attributes);
            }

            #[Override]
            public function getMethods(): array
            {
                ($this->read)();

                return parent::getMethods();
            }
        };
        $counting->namespacedName = $trait->namespacedName;

        return $counting;
    }

    private function findingsOfSlotWrapper(string $prefix, string $traits, string $members = ''): string
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write("tests/Gates/Fixtures/{$prefix}Wrapper.php", "<?php\n\nnamespace Intakt\\Sample;\n\n".$traits);
        $sandbox->write('tests/AliasCase.php', "<?php\n\nnamespace Intakt\\Sample;\n\nfinal class AliasCase extends \\PHPUnit\\Framework\\TestCase\n{\n    use {$prefix}Wrapper { testGo as testTry; }\n{$members}}\n");
        require_once $sandbox->root."/tests/Gates/Fixtures/{$prefix}Wrapper.php";

        return $this->ruleFindingsIn($sandbox);
    }

    // because each wrapper is judged twice, the sources, the wrapper, the test class's `use` and the expected findings name their classes with a prefix each run replaces
    /**
     * @return array<string, array{string, string, string, string, list<string>}>
     */
    private static function parityCases(): array
    {
        $required = static fn (string $visibility, string $name): string => "trait PRequired { abstract {$visibility} function {$name}(): void; }\n";
        $provided = static fn (string $methods): string => "trait PProvided { {$methods} }\n";
        $runs = 'public function testRuns(): void {}';
        $go = 'public function testGo(): void {}';
        $own = "    public function testTheCheckRuns(): void {}\n";
        $try = 'PWrapper { testGo as testTry; }';
        $taken = ['tests/ParityCase.php:7 P::testGo', 'tests/ParityCase.php:7 P::testTry'];
        $aliased = ['Wrapper.php:5 PWrapper::testGo', 'tests/ParityCase.php:7 P::testTry'];

        return [
            'an original beside an alias the class overrides' => [$required('protected', 'testGo').$provided($go), 'trait PWrapper { use PRequired, PProvided { PProvided::testGo as testTheCheckRuns; } }', 'PWrapper;', $own, ['Wrapper.php:5 PWrapper::testGo']],
            'an original beside an alias the class keeps' => [$required('protected', 'testGo').$provided($go), 'trait PWrapper { use PRequired, PProvided { PProvided::testGo as testTheCheckRuns; } }', 'PWrapper;', '', ['Wrapper.php:5 PWrapper::testGo']],
            'an original beside two aliases' => [$provided($go), "trait PWrapper {\n    use PProvided {\n        testGo as testTheCheckRuns;\n        testGo as testTheCheckEnds;\n    }\n}", 'PWrapper;', '', ['Wrapper.php:7 PWrapper::testGo']],
            'an original an inner wrapper aliases' => [$provided($go), 'trait PInner { use PProvided { testGo as testTheCheckRuns; } } trait PWrapper { use PInner; }', 'PWrapper;', '', ['Wrapper.php:5 PInner::testGo']],
            'a concrete method beside an abstract one' => [$required('protected', 'testGo').$provided($go), 'trait PWrapper { use PRequired, PProvided; }', 'PWrapper { testGo as testTheCheckRuns; }', '', ['tests/ParityCase.php:7 P::testGo']],
            'one alias for an abstract and a concrete method' => [$required('protected', 'testRuns').$provided($runs), 'trait PWrapper { use PRequired, PProvided { PRequired::testRuns as testGo; PProvided::testRuns as testGo; } }', $try, '', ['Wrapper.php:5 PWrapper::testGo', 'Wrapper.php:5 PWrapper::testRuns', 'tests/ParityCase.php:7 P::testTry']],
            'a direct method after an abstract alias' => [$required('protected', 'testRuns').$provided($runs.' '.$go), 'trait PWrapper { use PRequired, PProvided { PRequired::testRuns as protected testGo; } }', $try, '', $taken],
            'a direct method before an abstract alias' => [$required('protected', 'testRuns').$provided($runs.' '.$go), 'trait PWrapper { use PProvided, PRequired { PRequired::testRuns as protected testGo; } }', $try, '', $taken],
            'an alias after an abstract direct method' => [$required('protected', 'testGo').$provided($runs), 'trait PWrapper { use PRequired, PProvided { PProvided::testRuns as testGo; } }', $try, '', [$aliased[0], 'Wrapper.php:5 PWrapper::testRuns', $aliased[1]]],
            'an alias before an abstract direct method' => [$required('protected', 'testGo').$provided($runs), 'trait PWrapper { use PProvided, PRequired { PProvided::testRuns as testGo; } }', $try, '', [$aliased[0], 'Wrapper.php:5 PWrapper::testRuns', $aliased[1]]],
            'a protected direct method after a public abstract alias' => [$required('public', 'testRuns').$provided($runs.' protected function testGo(): void {}'), 'trait PWrapper { use PRequired, PProvided { PRequired::testRuns as public testGo; } }', $try, '', []],
            'a protected direct method before a public abstract alias' => [$required('public', 'testRuns').$provided($runs.' protected function testGo(): void {}'), 'trait PWrapper { use PProvided, PRequired { PRequired::testRuns as public testGo; } }', $try, '', []],
            'a protected alias after a public abstract direct method' => [$required('public', 'testGo').$provided('public function testTheCheckRuns(): void {}'), 'trait PWrapper { use PRequired, PProvided { PProvided::testTheCheckRuns as protected testGo; } }', $try, '', []],
            'a protected alias before a public abstract direct method' => [$required('public', 'testGo').$provided('public function testTheCheckRuns(): void {}'), 'trait PWrapper { use PProvided, PRequired { PProvided::testTheCheckRuns as protected testGo; } }', $try, '', []],
            'an alias an inner wrapper gives' => [$provided('public function helper(): void {}'), 'trait PInner { use PProvided { helper as testGo; } } trait PWrapper { use PInner; }', $try, '', ['Wrapper.php:5 PInner::testGo', 'tests/ParityCase.php:7 P::testTry']],
            'an original insteadof picks beside an alias' => ["trait PInner { protected function testGo(): void {} }\n".$provided($go), 'trait PWrapper { use PInner, PProvided { PProvided::testGo insteadof PInner; PProvided::testGo as testTheCheckRuns; } }', 'PWrapper;', '', ['Wrapper.php:5 PWrapper::testGo']],
            'a name on the line after its modifiers' => ['', "trait PProvided {\n    public function\n        testGo(): void {}\n}\ntrait PWrapper { use PProvided { testGo as testTheCheckRuns; } }", 'PWrapper;', '', ['Wrapper.php:7 PProvided::testGo']],
            'a name on the line after its attribute' => ['', "trait PProvided {\n    #[\PHPUnit\Framework\Attributes\Test]\n    public function go(): void {}\n}\ntrait PWrapper { use PProvided { go as testTheCheckRuns; } }", 'PWrapper;', '', ['Wrapper.php:7 PProvided::go']],
            'a hidden name on a line of its own the wrapper makes public' => ['', "trait PProvided {\n    private function\n        testGo(): void {}\n}\ntrait PWrapper { use PProvided { testGo as public; testGo as testTheCheckRuns; } }", 'PWrapper;', '', ['Wrapper.php:7 PProvided::testGo']],
            "a wrapper's own name on a line of its own" => ['', "trait PProvided { public function helper(): void {} }\ntrait PWrapper\n{\n    use PProvided { helper as protected help; }\n    public function\n        testGo(): void {}\n}", 'PWrapper { testGo as testTheCheckRuns; }', '', ['Wrapper.php:10 PWrapper::testGo']],
            'two names on one line of a trait without a wrapper' => ['', "trait PWrapper {\n    public function testGo(): void {} public function\n        testRuns(): void {}\n}", 'PWrapper { testGo as testTheCheckRuns; testRuns as testTheCheckEnds; }', '', ['Wrapper.php:6 PWrapper::testGo', 'Wrapper.php:7 PWrapper::testRuns']],
            'a visibility another modifier takes back' => [$provided('public function verify(): void {}'), 'trait PWrapper { use PProvided { verify as private; verify as final; } }', 'PWrapper { verify as testGo; }', '', ['tests/ParityCase.php:7 P::testGo']],
            'the same two modifiers in the other order' => [$provided('public function verify(): void {}'), 'trait PWrapper { use PProvided { verify as final; verify as private; } }', 'PWrapper { verify as testGo; }', '', []],
            'a public visibility another modifier takes back' => [$provided('protected function verify(): void {}'), 'trait PWrapper { use PProvided { verify as public; verify as final; } }', 'PWrapper { verify as testGo; }', '', []],
            'a wrapper that shares its line with its sources' => ['', 'trait PRequired { abstract protected function testGo(): void; } trait PProvided { public function helper(): void {} } trait PWrapper { use PProvided, PRequired { PProvided::helper as public testGo; } }', $try, '', $aliased],
        ];
    }
}
