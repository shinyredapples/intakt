<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubForge;

use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\GitHubForge\Infrastructure\OwnerAskMarker;
use Intakt\Plugin\GitHubForge\Infrastructure\VerdictComments;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(OwnerAskMarker::class)]
#[UsesClass(CommitId::class)]
#[UsesClass(VerdictComments::class)]
final class OwnerAskMarkerTest extends TestCase
{
    private const string HEAD = '1111111111111111111111111111111111111111';
    private const string OTHER_HEAD = '2222222222222222222222222222222222222222';
    private const string ROUND = '01a18cae-0000-7000-8000-000000000001';
    private const string DIGEST = 'abcdef0123456789abcdef0123456789abcdef0123456789abcdef0123456789';

    /**
     * @return iterable<string, array{string}>
     */
    public static function asksForTheSecondPart(): iterable
    {
        $heading = '**Waiting for the owner** (head '.self::HEAD.'), continued';

        yield 'this release' => ["Any text.\n\n<!-- intakt-owner-ask: ".self::HEAD.' part 2 -->'];
        yield 'one a verdict raised' => ["Any text.\n\n<!-- intakt-owner-ask: ".self::HEAD.' part 2 raised by '.self::DIGEST.' -->'];
        yield 'the release that named the round and a digest' => [$heading."\n\n- <code>bin/check</code>\n\n<!-- intakt-owner-ask: ".self::ROUND.' '.self::DIGEST.' part 2 -->'];
        yield 'the release that named only the round' => [$heading."\n\n- <code>bin/check</code>\n\n<!-- intakt-owner-ask: ".self::ROUND.' part 2 -->'];
        yield 'whitespace after an earlier marker' => [$heading."\r\n\r\n<!-- intakt-owner-ask: ".self::ROUND.' '.self::DIGEST." part 2 -->\r\n"];
    }

    #[DataProvider('asksForTheSecondPart')]
    public function testAnAskOfTheHeadCountsWhicheverReleasePostedIt(string $body): void
    {
        self::assertTrue(new OwnerAskMarker(new CommitId(self::HEAD), 2)->marks($body));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function otherComments(): iterable
    {
        $heading = '**Waiting for the owner** (head '.self::HEAD.')';
        $marker = '<!-- intakt-owner-ask: '.self::ROUND.' '.self::DIGEST.' part %d -->';

        yield 'another head of this release' => ["Any text.\n\n<!-- intakt-owner-ask: ".self::OTHER_HEAD.' part 2 -->'];
        yield 'another head a verdict raised' => ["Any text.\n\n<!-- intakt-owner-ask: ".self::OTHER_HEAD.' part 2 raised by '.self::DIGEST.' -->'];
        yield 'another part a verdict raised' => ["Any text.\n\n<!-- intakt-owner-ask: ".self::HEAD.' part 1 raised by '.self::DIGEST.' -->'];
        yield 'another head of an earlier release' => ['**Waiting for the owner** (head '.self::OTHER_HEAD.")\n\n".sprintf($marker, 2)];
        yield 'another part of an earlier release' => [$heading."\n\n".sprintf($marker, 1)];
        yield 'a part number that only ends the same' => [$heading."\n\n".sprintf($marker, 12)];
        yield 'an earlier marker quoted before the end' => [$heading."\n\n".sprintf($marker, 2)."\n\nMore text."];
        yield 'an earlier marker under another text' => ['A note on '.$heading."\n\n".sprintf($marker, 2)];
        yield 'the heading alone' => [$heading];
        yield 'a verdict of the head' => ['**Review by Intakt** (head '.self::HEAD.")\n\n<!-- intakt-verdict: ".self::ROUND.' -->'];
    }

    #[DataProvider('otherComments')]
    public function testAnotherCommentIsNoAskForThePart(string $body): void
    {
        self::assertFalse(new OwnerAskMarker(new CommitId(self::HEAD), 2)->marks($body));
    }

    public function testAMarkerNamesTheVerdictThatRaisedTheRequestAndOnlyAtTheEndOfTheText(): void
    {
        $head = new CommitId(self::HEAD);
        $raised = "Any text.\n\n".new OwnerAskMarker($head, 1, self::DIGEST)->text;
        $marker = new OwnerAskMarker($head, 1);

        self::assertSame([self::DIGEST, null, null], array_map($marker->raisedByIn(...), [$raised."\r\n", $raised."\n\nMore text.", "Any text.\n\n".$marker->text]));
    }
}
