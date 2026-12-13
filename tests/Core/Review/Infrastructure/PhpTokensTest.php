<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\Infrastructure;

use Intakt\Core\Review\Infrastructure\PhpTokens;
use PhpToken;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(PhpTokens::class)]
final class PhpTokensTest extends TestCase
{
    public function testAFileThatParsesSaysSo(): void
    {
        self::assertTrue(PhpTokens::of('<?php final class Cart {}')->parses());
    }

    public function testAFileWithASyntaxErrorDoesNotParseButKeepsItsTokens(): void
    {
        $tokens = PhpTokens::of('<?php final class Cart {');

        self::assertFalse($tokens->parses());
        self::assertSame('Cart', $this->textsOf($tokens)[2]);
    }

    public function testADuplicateMethodStillParsesBecauseOnlyTheCompilerRefusesIt(): void
    {
        self::assertTrue(PhpTokens::of('<?php final class Cart { function save() {} function save() {} }')->parses());
    }

    public function testAReservedWordUsedAsANamedArgumentIsAPlainNameInAParsedFile(): void
    {
        $class = array_find(PhpTokens::of('<?php foo(class: 1);')->tokens, static fn (PhpToken $token): bool => 'class' === $token->text);

        self::assertNotNull($class);
        self::assertTrue($class->is(T_STRING));
    }

    /**
     * @return list<string>
     */
    private function textsOf(PhpTokens $tokens): array
    {
        return array_values(array_map(static fn (PhpToken $token): string => $token->text, array_filter($tokens->tokens, static fn (PhpToken $token): bool => !$token->isIgnorable())));
    }
}
