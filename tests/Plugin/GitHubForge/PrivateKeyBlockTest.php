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
        self::assertSame(PrivateKeyBlock::Open, PrivateKeyBlock::Closed->after('key: '.$this->marker('BEGIN RSA PRIVATE KEY')));
    }

    public function testABeginLineWithoutAKindOpensABlock(): void
    {
        self::assertSame(PrivateKeyBlock::Open, PrivateKeyBlock::Closed->after($this->marker('BEGIN PRIVATE KEY')));
    }

    public function testABodyLineKeepsABlockOpen(): void
    {
        self::assertSame(PrivateKeyBlock::Open, PrivateKeyBlock::Open->after(str_repeat('QUJD', 8)));
    }

    public function testAnEndLineClosesAnOpenBlock(): void
    {
        self::assertSame(PrivateKeyBlock::Closed, PrivateKeyBlock::Open->after($this->marker('END RSA PRIVATE KEY')));
    }

    public function testABlockThatEndsAndBeginsAgainOnOneLineStaysOpen(): void
    {
        self::assertSame(PrivateKeyBlock::Open, PrivateKeyBlock::Open->after($this->marker('END EC PRIVATE KEY').' '.$this->marker('BEGIN EC PRIVATE KEY')));
    }

    public function testABlockOpenedAndClosedOnOneLineLeavesItClosed(): void
    {
        self::assertSame(PrivateKeyBlock::Closed, PrivateKeyBlock::Closed->after($this->marker('BEGIN EC PRIVATE KEY').'abc'.$this->marker('END EC PRIVATE KEY')));
    }

    public function testAPublicKeyOpensNoBlock(): void
    {
        self::assertSame(PrivateKeyBlock::Closed, PrivateKeyBlock::Closed->after($this->marker('BEGIN PUBLIC KEY')));
    }

    public function testAnEndLineOutsideABlockLeavesItClosed(): void
    {
        self::assertSame(PrivateKeyBlock::Closed, PrivateKeyBlock::Closed->after($this->marker('END RSA PRIVATE KEY')));
    }

    // Built from its parts, because a whole key marker in the source would read as a leaked key to the secret scanners.
    private function marker(string $label): string
    {
        return str_repeat('-', 5).$label.str_repeat('-', 5);
    }
}
