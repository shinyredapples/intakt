<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubForge;

use Intakt\Plugin\GitHubForge\Infrastructure\VerdictComments;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(VerdictComments::class)]
final class VerdictCommentsTest extends TestCase
{
    private const string MARKER = '<!-- intakt-verdict: 0198c1a0-0000-7000-8000-000000000001 -->';

    public function testABodyEndingWithTheMarkerAndTrailingWhitespaceIsTheVerdict(): void
    {
        self::assertTrue(VerdictComments::endsWithMarker("Intakt approves this head.\n\n".self::MARKER." \n\t", self::MARKER));
    }

    public function testABodyQuotingTheMarkerEarlierIsNotTheVerdict(): void
    {
        self::assertFalse(VerdictComments::endsWithMarker('A note quoting '.self::MARKER.' in its text.', self::MARKER));
    }
}
