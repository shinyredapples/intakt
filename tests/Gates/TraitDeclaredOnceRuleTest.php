<?php

declare(strict_types=1);

namespace Intakt\Tests\Gates;

use Intakt\Gates\PhpStan\RepositoryCode;
use Intakt\Gates\PhpStan\TraitDeclaredOnceRule;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;

/**
 * @extends PhpStanRuleTestCase<TraitDeclaredOnceRule>
 */
#[CoversClass(TraitDeclaredOnceRule::class)]
#[UsesClass(RepositoryCode::class)]
final class TraitDeclaredOnceRuleTest extends PhpStanRuleTestCase
{
    #[DataProvider('files')]
    public function testATraitDeclaredMoreThanOnceInAFileFailsStaticAnalysis(string $file, string $expected): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write('tests/Declared.php', "<?php\n".$file);

        self::assertSame($expected, $this->ruleFindingsIn($sandbox));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function files(): iterable
    {
        $finding = 'tests/Declared.php:%d intakt.traitDeclaredOnce Trait %s is declared more than once in this file: declare it once, or under two names.';

        yield 'both branches on one line' => ["namespace Intakt\\Sample;\nif (false) { trait TwiceOnALine { } } else { trait TwiceOnALine { } }\n", sprintf($finding, 3, 'Intakt\Sample\TwiceOnALine')];
        yield 'both branches on lines of their own, in two letter cases' => ["if (false) {\n    trait TwiceCased { }\n} else {\n    trait TWICECASED { }\n}\n", sprintf($finding, 5, 'TWICECASED')];
        yield 'two traits of one name in two namespaces' => ["namespace Intakt\\OnceA { trait OnceNamed { } }\nnamespace Intakt\\OnceB { trait OnceNamed { } }\n", ''];
    }

    protected function ruleFor(string $root): TraitDeclaredOnceRule
    {
        return new TraitDeclaredOnceRule($root);
    }
}
