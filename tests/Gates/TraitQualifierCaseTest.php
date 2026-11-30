<?php

declare(strict_types=1);

namespace Intakt\Tests\Gates;

use Intakt\Gates\PhpStan\TestMethodCollector;
use Intakt\Gates\PhpStan\TestMethodSentenceRule;
use Intakt\Gates\PhpStan\TestProviderCollector;
use Intakt\Gates\PhpStan\TraitAliasCollector;
use Intakt\Gates\PhpStan\TraitMethodLineCollector;
use Override;
use PhpParser\Node;
use PHPStan\Collectors\Collector;
use PHPStan\Parser\Parser;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;

/**
 * @extends PhpStanRuleTestCase<TestMethodSentenceRule>
 */
#[CoversClass(TestMethodSentenceRule::class)]
#[CoversClass(TestMethodCollector::class)]
#[CoversClass(TraitAliasCollector::class)]
final class TraitQualifierCaseTest extends PhpStanRuleTestCase
{
    #[DataProvider('placements')]
    public function testATraitQualifierInAnotherCaseKeepsTheOriginalAtItsNameLineAndSkipsTheProtectedAlias(string $folder, string $suffix): void
    {
        $file = "$folder/ParityTraits.php";
        $sandbox = $this->wrapperSandbox($file, "QualifierCase$suffix", 'protected');

        self::assertTrue(new ReflectionMethod("QualifierCase$suffix\\IndexedCase", 'testGo')->isPublic());
        self::assertTrue(new ReflectionMethod("QualifierCase$suffix\\IndexedCase", 'testTry')->isProtected());
        $findings = $this->ruleFindingsIn($sandbox);
        self::assertStringContainsString("$file:6 intakt.testMethodSentence Test method QualifierCase$suffix\\Leaf::testGo()", $findings);
        self::assertStringNotContainsString('::testTry()', $findings);
    }

    #[DataProvider('placements')]
    public function testAPublicAliasBehindATraitQualifierInAnotherCaseIsReported(string $folder, string $suffix): void
    {
        $file = "$folder/ParityTraits.php";
        $sandbox = $this->wrapperSandbox($file, "PublicQualifierCase$suffix", 'public');

        self::assertTrue(new ReflectionMethod("PublicQualifierCase$suffix\\IndexedCase", 'testTry')->isPublic());
        self::assertStringContainsString('::testTry()', $this->ruleFindingsIn($sandbox));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function placements(): iterable
    {
        yield 'analyzed' => ['tests/Analyzed', 'Read'];
        yield 'left out' => ['tests/Gates/Fixtures', 'Omitted'];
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

        return [new TestMethodCollector(), new TraitAliasCollector($parser), new TraitMethodLineCollector(), new TestProviderCollector(self::createReflectionProvider())];
    }

    private function wrapperSandbox(string $file, string $namespace, string $aliasVisibility): Sandbox
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write($file, "<?php\nnamespace $namespace;\n#[ReviewMarker]\ntrait Leaf {\n    protected function\n        testGo(): void {}\n}\ntrait Spare { protected function testGo(): void {} }\ntrait Wrapper {\n    use Leaf, Spare {\n        LEAF::testGo insteadof SPARE;\n        LEAF::testGo as public;\n        LEAF::testGo as $aliasVisibility testTry;\n    }\n}\n");
        require_once $sandbox->root.'/'.$file;
        $sandbox->write('tests/IndexedCase.php', "<?php\nnamespace $namespace;\nfinal class IndexedCase extends \\PHPUnit\\Framework\\TestCase { use Wrapper; }\n");
        require_once $sandbox->root.'/tests/IndexedCase.php';

        return $sandbox;
    }
}
