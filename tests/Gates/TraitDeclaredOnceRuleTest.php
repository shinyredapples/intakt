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

    public function testAWrapperWhoseBranchesBringAnAbstractMethodOrNoMethodFailsStaticAnalysis(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write('tests/AbstractBranch.php', "<?php\ntrait AbstractBranchSlot { abstract protected function testGo(): void; }\ntrait AbstractBranchSource { public function helper(): void {} }\nif (false) { trait AbstractBranchWrapper { use AbstractBranchSlot; } } else { trait AbstractBranchWrapper { use AbstractBranchSource { helper as testGo; } } }\n");
        $sandbox->write('tests/EmptyBranch.php', "<?php\ntrait EmptyBranchSource { public function testGo(): void {} }\nif (false) { trait EmptyBranchWrapper {} } else { trait EmptyBranchWrapper { use EmptyBranchSource; } }\n");

        self::assertSame(
            'tests/AbstractBranch.php:4 intakt.traitDeclaredOnce Trait AbstractBranchWrapper is declared more than once in this file: declare it once, or under two names.'."\n"
            .'tests/EmptyBranch.php:3 intakt.traitDeclaredOnce Trait EmptyBranchWrapper is declared more than once in this file: declare it once, or under two names.',
            $this->ruleFindingsIn($sandbox),
        );
    }

    protected function ruleFor(string $root): TraitDeclaredOnceRule
    {
        return new TraitDeclaredOnceRule($root);
    }
}
