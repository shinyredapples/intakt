<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\Infrastructure;

use Intakt\Core\Review\Infrastructure\PhpTokens;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

#[CoversClass(PhpTokens::class)]
final class PhpTokensTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function keywordsThatDeclareNothing(): iterable
    {
        yield 'a named argument' => ['<?php foo(class: 1);'];
        yield 'a class constant reference' => ['<?php $name = Cart::class;'];
        yield 'a nullsafe property' => ['<?php $name = $cart?->class;'];
        yield 'an anonymous class' => ['<?php $cart = new class {};'];
    }

    public function testAStringSegmentSpelledAsPunctuationIsNoPunctuation(): void
    {
        $tokens = PhpTokens::of('<?php echo "$x}";');
        $segment = $this->nth($tokens, 4);

        self::assertSame('}', $tokens->at($segment)->text);
        self::assertFalse($tokens->is($segment, ['}']));
        self::assertSame(0, $tokens->depthChange($segment));
    }

    public function testBracedInterpolationOpensAGroupItsPlainBraceCloses(): void
    {
        $tokens = PhpTokens::of('<?php echo "{$x}";');

        self::assertSame(1, $tokens->depthChange($this->nth($tokens, 3)));
        self::assertSame(-1, $tokens->depthChange($this->nth($tokens, 5)));
    }

    public function testAFileThatParsesSaysSo(): void
    {
        self::assertTrue(PhpTokens::of('<?php final class Cart {}')->parses());
    }

    public function testAFileWithASyntaxErrorDoesNotParseButKeepsItsTokens(): void
    {
        $tokens = PhpTokens::of('<?php final class Cart {');

        self::assertFalse($tokens->parses());
        self::assertSame('Cart', $tokens->at($this->nth($tokens, 3))->text);
    }

    #[TestWith(['<?php final final class Cart {}'])]
    #[TestWith(['<?php class Cart { public private $total; }'])]
    public function testAFileWithADuplicateModifierDoesNotParseButKeepsItsTokens(string $source): void
    {
        $tokens = PhpTokens::of($source);

        self::assertFalse($tokens->parses());
        self::assertContains('Cart', array_map(static fn (int $i): string => $tokens->at($i)->text, range(0, $tokens->last())));
    }

    public function testADuplicateMethodStillParsesBecauseOnlyTheCompilerRefusesIt(): void
    {
        self::assertTrue(PhpTokens::of('<?php final class Cart { function save() {} function save() {} }')->parses());
    }

    public function testAReservedWordUsedAsANamedArgumentIsAPlainNameInAParsedFile(): void
    {
        $tokens = PhpTokens::of('<?php foo(class: 1);');

        self::assertTrue($tokens->at($this->nth($tokens, 3))->is(T_STRING));
    }

    #[DataProvider('keywordsThatDeclareNothing')]
    public function testAClassKeywordWithoutAFollowingNameDeclaresNothing(string $source): void
    {
        $tokens = PhpTokens::loose($source);

        self::assertNull($tokens->declaredNameAfter($this->indexOf($tokens, 'class')));
    }

    public function testAClassKeywordFollowedByANameDeclaresThatName(): void
    {
        $tokens = PhpTokens::loose('<?php final class Cart {}');
        $name = $tokens->declaredNameAfter($this->indexOf($tokens, 'class'));

        self::assertNotNull($name);
        self::assertSame('Cart', $tokens->at($name)->text);
    }

    public function testAFunctionReturningByReferenceStillNamesItself(): void
    {
        $tokens = PhpTokens::loose('<?php function &total() {}');
        $name = $tokens->functionNameAfter($this->indexOf($tokens, 'function'));

        self::assertNotNull($name);
        self::assertSame('total', $tokens->at($name)->text);
    }

    public function testOnlyANewClassOpensAnAnonymousClass(): void
    {
        $tokens = PhpTokens::loose('<?php new class (1) {}; foo(class: 2);');

        self::assertTrue($tokens->opensAnonymousClass($this->indexOf($tokens, 'class')));
        self::assertFalse($tokens->opensAnonymousClass($this->nth($tokens, 11)));
    }

    public function testTheConstantNamesOfOneStatementAreTheNamesBeforeEachAssignment(): void
    {
        $tokens = PhpTokens::loose('<?php const LIMIT = 10, NAMES = [1, 2], PAIR = ["a" => 1]; $x = 1;');
        $const = $this->indexOf($tokens, 'const');

        self::assertSame(['LIMIT', 'NAMES', 'PAIR'], $tokens->constantNamesBetween($const, $tokens->statementEnd($const)));
    }

    public function testAClosingTagEndsAStatement(): void
    {
        $tokens = PhpTokens::loose("<?php use Shop\\Money ?>\n<?php");
        $use = $this->indexOf($tokens, 'use');

        self::assertSame(' Shop\Money ', $tokens->textBetween($use, $tokens->statementEnd($use)));
    }

    public function testATraitUseEndsAfterItsAdaptationBlock(): void
    {
        $tokens = PhpTokens::loose('<?php class Cart { use Totals { total as protected sum; } }');

        self::assertSame($tokens->last(), $tokens->next($tokens->traitUseEnd($this->indexOf($tokens, 'use'))));
    }

    private function indexOf(PhpTokens $tokens, string $text): int
    {
        for ($i = $tokens->next(-1); null !== $i; $i = $tokens->next($i)) {
            if ($text === $tokens->at($i)->text) {
                return $i;
            }
        }

        self::fail(sprintf('No token "%s".', $text));
    }

    // Counted from 1 over the tokens a scan steps on, because whitespace, comments and the open tag never decide a declaration.
    private function nth(PhpTokens $tokens, int $n): int
    {
        $i = -1;

        for ($seen = 0; $seen < $n; ++$seen) {
            $i = $tokens->next($i) ?? self::fail(sprintf('Fewer than %d tokens.', $n));
        }

        return $i;
    }
}
