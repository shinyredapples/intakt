<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\HandBack\Domain;

use Intakt\Core\HandBack\Domain\GatesCacheKey;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(GatesCacheKey::class)]
final class GatesCacheKeyTest extends TestCase
{
    private const string LISTING = "100644 blob aaaa\tcomposer.lock\0100644 blob bbbb\tconfig/gates/rector.php\0";

    public function testTheSameFilesOnTheSamePlatformGiveTheSameKey(): void
    {
        self::assertSame(GatesCacheKey::of(self::LISTING, '8.5.12')->value, GatesCacheKey::of(self::LISTING, '8.5.12')->value);
        self::assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', GatesCacheKey::of(self::LISTING, '8.5.12')->value);
    }

    // Compared with the first version's digest, because an entry saved under it can hold no analyser's result.
    public function testTheSameInputsNoLongerGiveTheKeyOfTheFirstVersion(): void
    {
        self::assertNotSame(hash('sha256', '6:8.5.12'.strlen(self::LISTING).':'.self::LISTING), GatesCacheKey::of(self::LISTING, '8.5.12')->value);
    }

    public function testAChangedFileGivesAnotherKey(): void
    {
        self::assertNotSame(GatesCacheKey::of(self::LISTING, '8.5.12')->value, GatesCacheKey::of(str_replace('bbbb', 'cccc', self::LISTING), '8.5.12')->value);
    }

    public function testAChangedPlatformGivesAnotherKey(): void
    {
        self::assertNotSame(GatesCacheKey::of(self::LISTING, '8.5.12')->value, GatesCacheKey::of(self::LISTING, '8.5.13')->value);
    }

    public function testBytesMovedBetweenThePlatformAndTheFilesGiveAnotherKey(): void
    {
        self::assertNotSame(GatesCacheKey::of('bc', 'a')->value, GatesCacheKey::of('c', 'ab')->value);
    }
}
