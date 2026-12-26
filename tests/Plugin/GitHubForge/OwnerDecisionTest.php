<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubForge;

use Intakt\Plugin\GitHubForge\Domain\CiFinding;
use Intakt\Plugin\GitHubForge\Domain\CiScanResult;
use Intakt\Plugin\GitHubForge\Domain\HeldChange;
use Intakt\Plugin\GitHubForge\Domain\OwnerDecision;
use Intakt\Plugin\GitHubForge\Domain\PushRequest;
use Intakt\Plugin\GitHubForge\Domain\WorkflowFinding;
use Intakt\Plugin\GitHubForge\Domain\WorkflowRisk;
use Intakt\Plugin\GitHubForge\Domain\WorkflowSide;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(OwnerDecision::class)]
#[UsesClass(PushRequest::class)]
#[UsesClass(HeldChange::class)]
#[UsesClass(CiScanResult::class)]
#[UsesClass(CiFinding::class)]
#[UsesClass(WorkflowFinding::class)]
final class OwnerDecisionTest extends TestCase
{
    private const string HEAD = 'a1b2c3d4e5f60718293a4b5c6d7e8f9001122334';

    /**
     * @return iterable<string, array{string}>
     */
    public static function decisions(): iterable
    {
        yield 'an approval' => ['approve '.self::HEAD];
        yield 'a send-back' => ['changes '.self::HEAD];
        yield 'a SHA-256 commit id' => ['approve '.str_repeat('ab', 32)];
        yield 'capital letters' => ['APPROVE '.strtoupper(self::HEAD)];
        yield 'white space around it' => [" \r\n\tchanges  ".self::HEAD."\n"];
        yield 'a NUL byte before it, which trim() drops' => ["\0approve ".self::HEAD];
        yield 'a note after the send-back' => ['changes '.self::HEAD."\n\nThe retry must stop after three tries."];
        yield 'a note on the same line' => ['changes '.self::HEAD.': the retry never stops.'];
        yield 'a hidden marker after it' => ['approve '.self::HEAD."\n\n<!-- intakt:once sizing-abc -->"];
        yield 'a hidden marker before it' => ["<!-- a\nb --> <!-- c -->\napprove ".self::HEAD];
        yield 'a hidden marker inside it' => ['approve<!-- x -->'.self::HEAD];
    }

    #[DataProvider('decisions')]
    public function testATextThatStartsWithAnOwnerCommandIsADecision(string $text): void
    {
        self::assertTrue(OwnerDecision::isWrittenIn($text));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function otherTexts(): iterable
    {
        yield 'an empty text' => [''];
        yield 'a round outcome' => ['Two reviewers approve.'];
        yield 'a verdict block' => ["**Review by Intakt**\n\n```json\n{\"verdict\":\"approve\",\"head\":\"".self::HEAD."\"}\n```"];
        yield 'a request that names the command' => ['To approve this head, comment `approve '.self::HEAD.'`.'];
        yield 'a quoted command' => ['> approve '.self::HEAD];
        yield 'a command shown as code' => ['`approve '.self::HEAD.'`'];
        yield 'a command without a commit id' => ['approve the push when you are ready'];
        yield 'an abbreviated commit id, which approves nothing' => ['approve '.substr(self::HEAD, 0, 12)];
        yield 'one digit too many' => ['approve '.self::HEAD.'0'];
        yield 'another word' => ['approved '.self::HEAD];
        yield 'a command inside a hidden marker only' => ['<!-- approve '.self::HEAD.' --> Done.'];
    }

    #[DataProvider('otherTexts')]
    public function testATextThatOnlyMentionsAnOwnerCommandIsNoDecision(string $text): void
    {
        self::assertFalse(OwnerDecision::isWrittenIn($text));
    }

    public function testThePushRequestThatShowsTheOwnerTheCommandIsNoDecision(): void
    {
        $finding = new CiFinding(WorkflowSide::Main, '.github/workflows/ci.yml', new WorkflowFinding(WorkflowRisk::Unreadable, 9, 'the runner comes from a variable'));

        self::assertFalse(OwnerDecision::isWrittenIn(new PushRequest()->for(new HeldChange(self::HEAD, '+approve '.self::HEAD."\n"), new CiScanResult([$finding], ['bin/check']))));
    }

    public function testATextTheSearchCannotFinishCountsAsADecision(): void
    {
        $limit = ini_set('pcre.backtrack_limit', '1');
        $jit = ini_set('pcre.jit', '0');

        try {
            self::assertTrue(OwnerDecision::isWrittenIn('<!-- a long hidden marker --> Two reviewers approve.'));
        } finally {
            ini_set('pcre.backtrack_limit', (string) $limit);
            ini_set('pcre.jit', (string) $jit);
        }
    }
}
