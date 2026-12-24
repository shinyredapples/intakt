<?php

declare(strict_types=1);

namespace Intakt\Tests\JourneyPage;

use Iterator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(TokenReading::class)]
final class TokenReadingTest extends TestCase
{
    #[DataProvider('tokenCounts')]
    public function testTokensFromAMillionOnAreWrittenInMillionsWithTheirKind(int $tokens, string $short): void
    {
        self::assertSame($short.' measured', new TokenReading()->measured($tokens));
        self::assertSame($short.' estimated', new TokenReading()->estimated($tokens));
    }

    /**
     * @return Iterator<string, array{int, string}>
     */
    public static function tokenCounts(): Iterator
    {
        yield 'none' => [0, '0'];
        yield 'just below a million' => [999_999, '999999'];
        yield 'a million' => [1_000_000, '1.00M'];
        yield 'a hundred million' => [100_000_000, '100M'];
    }
}
