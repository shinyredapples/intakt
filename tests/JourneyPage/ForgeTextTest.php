<?php

declare(strict_types=1);

namespace Intakt\Tests\JourneyPage;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ForgeText::class)]
final class ForgeTextTest extends TestCase
{
    public function testAnAngleBracketIsWrittenAsAnEntity(): void
    {
        self::assertSame('a &lt;\!\-\- b', new ForgeText()->literal('a <!-- b'));
    }

    public function testMarkdownIsWrittenEscapedAndNeverRaw(): void
    {
        self::assertSame('\[label\]\(\#anchor\)\{\: title=\"x\"\} \!\[img\]\(x\.png\) \*em\* \`code\`', new ForgeText()->literal('[label](#anchor){: title="x"} ![img](x.png) *em* `code`'));
    }

    public function testABackslashIsEscapedOnceBeforeThePunctuationAfterIt(): void
    {
        self::assertSame('a\\\\\*b', new ForgeText()->literal('a\*b'));
    }

    public function testEveryListedPunctuationCharacterIsEscaped(): void
    {
        self::assertSame('\\\\\`\*\_\{\}\[\]\(\)\#\+\-\.\!\:\|\"\\\'\$\>', new ForgeText()->literal('\`*_{}[]()#+-.!:|"\'$>'));
    }

    public function testPunctuationOutsideTheListIsKeptAsItIs(): void
    {
        self::assertSame('a=b, c; d?', new ForgeText()->literal(' a=b, c; d? '));
    }

    public function testEachLineBreakBecomesOneSpace(): void
    {
        self::assertSame('a b c d', new ForgeText()->literal("a\r\nb\rc\nd"));
    }

    public function testNonAsciiTextIsKeptByteForByte(): void
    {
        self::assertSame('Ångström Ålesund ąх… Выход Wąż 😅', new ForgeText()->literal('Ångström Ålesund ąх… Выход Wąż 😅'));
    }

    public function testATildeIsWrittenAsAnEntitySoItCannotStrikeThrough(): void
    {
        self::assertSame('&#126;&#126;draft&#126;&#126;', new ForgeText()->literal('~~draft~~'));
    }

    public function testAnAmpersandIsWrittenAsAnEntitySoNoEntityRenders(): void
    {
        self::assertSame('&amp;copy; &amp;quot; a &lt; b', new ForgeText()->literal('&copy; &quot; a < b'));
    }
}
