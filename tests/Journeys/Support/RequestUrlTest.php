<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys\Support;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(RequestUrl::class)]
final class RequestUrlTest extends TestCase
{
    public function testAnAbsolutePathReplacesThePathOfTheBase(): void
    {
        self::assertSame('http://localhost:7780/mcp/review', RequestUrl::of('/mcp/review', 'http://localhost:7780/board/'));
    }

    public function testARelativePathIsResolvedUnderTheBase(): void
    {
        self::assertSame('http://localhost:7780/mcp/review', RequestUrl::of('mcp/review', 'http://localhost:7780/'));
    }

    public function testDotSegmentsAreRemoved(): void
    {
        self::assertSame('https://localhost/v1/messages', RequestUrl::of('../v1/messages', 'https://localhost/mcp/'));
    }

    public function testAnAbsoluteUrlKeepsItsOwnAddress(): void
    {
        self::assertSame('https://localhost/v1/messages', RequestUrl::of('https://localhost/v1/messages', 'http://localhost:7780/'));
    }

    public function testWithoutABaseTheUrlStaysAsGiven(): void
    {
        self::assertSame('/mcp/review', RequestUrl::of('/mcp/review', null));
    }
}
