<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubForge;

use Intakt\Plugin\GitHubForge\Infrastructure\PrivateKeyBlock;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(PrivateKeyBlock::class)]
final class PrivateKeyBlockTest extends TestCase
{
    public function testABeginLineOpensABlock(): void
    {
        self::assertSame(PrivateKeyBlock::Open, PrivateKeyBlock::Closed->after('key: '.self::marker('BEGIN RSA PRIVATE KEY')));
    }

    public function testABeginLineWithoutAKindOpensABlock(): void
    {
        self::assertSame(PrivateKeyBlock::Open, PrivateKeyBlock::Closed->after(self::marker('BEGIN PRIVATE KEY')));
    }

    public function testABodyLineKeepsABlockOpen(): void
    {
        self::assertSame(PrivateKeyBlock::Open, PrivateKeyBlock::Open->after(str_repeat('QUJD', 8)));
    }

    public function testAnEndLineClosesAnOpenBlock(): void
    {
        self::assertSame(PrivateKeyBlock::Closed, PrivateKeyBlock::Open->after(self::marker('END RSA PRIVATE KEY')));
    }

    public function testABlockThatEndsAndBeginsAgainOnOneLineStaysOpen(): void
    {
        self::assertSame(PrivateKeyBlock::Open, PrivateKeyBlock::Open->after(self::marker('END EC PRIVATE KEY').' '.self::marker('BEGIN EC PRIVATE KEY')));
    }

    public function testABlockOpenedAndClosedOnOneLineLeavesItClosed(): void
    {
        self::assertSame(PrivateKeyBlock::Closed, PrivateKeyBlock::Closed->after(self::marker('BEGIN EC PRIVATE KEY').'abc'.self::marker('END EC PRIVATE KEY')));
    }

    public function testAPublicKeyOpensNoBlock(): void
    {
        self::assertSame(PrivateKeyBlock::Closed, PrivateKeyBlock::Closed->after(self::marker('BEGIN PUBLIC KEY')));
    }

    public function testAnEndLineOutsideABlockLeavesItClosed(): void
    {
        self::assertSame(PrivateKeyBlock::Closed, PrivateKeyBlock::Closed->after(self::marker('END RSA PRIVATE KEY')));
    }

    // Built from its parts, because a whole key marker in the source would read as a leaked key to the secret scanners.
    private static function marker(string $label): string
    {
        return str_repeat('-', 5).$label.str_repeat('-', 5);
    }
}
