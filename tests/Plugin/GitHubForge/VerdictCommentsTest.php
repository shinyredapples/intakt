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

    public function testABodyOfTheCommentABlankLineAndTheMarkerWithTrailingWhitespaceStatesTheComment(): void
    {
        self::assertTrue(VerdictComments::states("Review cycles used up (4 of 4).\n\n".self::MARKER."\n", 'Review cycles used up (4 of 4).', self::MARKER));
    }

    public function testABodyUnderTheSameMarkerStatingAnotherTextDoesNotStateTheComment(): void
    {
        self::assertFalse(VerdictComments::states("Review cycles used up (4 of 4).\n\n".self::MARKER, 'Review cycles used up (5 of 5).', self::MARKER));
    }

    public function testTheMarkedBodyAPostWritesStatesItsCommentAndEndsWithItsMarker(): void
    {
        $body = VerdictComments::markedBody('Review cycles used up (4 of 4).', self::MARKER);

        self::assertSame("Review cycles used up (4 of 4).\n\n".self::MARKER, $body);
        self::assertTrue(VerdictComments::states($body, 'Review cycles used up (4 of 4).', self::MARKER));
        self::assertTrue(VerdictComments::endsWithMarker($body, self::MARKER));
    }
}
