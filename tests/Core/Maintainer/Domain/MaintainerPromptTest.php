<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Maintainer\Domain;

use Intakt\Core\Maintainer\Domain\MaintainerPrompt;
use Intakt\Core\Maintainer\Domain\SentBackPullRequest;
use Intakt\Core\Review\Contract\Fence;
use Intakt\Core\Review\Contract\FencedText;
use Intakt\Core\Review\Contract\PromptAssembly;
use Intakt\Core\Review\Contract\PromptCut;
use Intakt\Core\Review\Contract\PromptPart;
use Intakt\Core\Watcher\Contract\ListedHead;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(MaintainerPrompt::class)]
#[CoversClass(SentBackPullRequest::class)]
#[UsesClass(Fence::class)]
#[UsesClass(FencedText::class)]
#[UsesClass(PromptAssembly::class)]
#[UsesClass(PromptCut::class)]
#[UsesClass(PromptPart::class)]
#[UsesClass(ListedHead::class)]
final class MaintainerPromptTest extends TestCase
{
    public function testEveryValueReachesThePromptOnlyInsideAFence(): void
    {
        $prompt = $this->prompt()->textFor($this->sentBack('5', 'MARKER-NOTE'));

        self::assertStringContainsString('MARKER-NOTE', $prompt);
        $outside = preg_replace('/<<<UNTRUSTED [a-z ]+ (fence-[0-9a-f]{16})>>>\n.*?\n<<<END \1>>>/s', '', $prompt);
        self::assertStringNotContainsString('MARKER-', (string) $outside);
    }

    public function testOneInputHoldsEachSentBackPullRequestWithItsOwnNote(): void
    {
        $prompt = $this->prompt()->textFor($this->sentBack('5', 'Rename it.'), $this->sentBack('6', ''), $this->sentBack('7', 'Drop it.'));

        self::assertSame(1, substr_count($prompt, 'You are the Maintainer of a code base.'));
        self::assertMatchesRegularExpression('/MARKER-PULL-5\n.*Rename it\..*MARKER-PULL-6\n.*The owner left no note for this pull request\..*MARKER-PULL-7\n.*Drop it\./s', $prompt);
    }

    public function testANoteIsCutOnlyPastTheCeiling(): void
    {
        $longest = str_repeat('a', PromptCut::CEILING_BYTES);

        self::assertStringNotContainsString('Intakt cut this text', $this->prompt()->textFor($this->sentBack('5', $longest)));
        self::assertStringContainsString('Intakt cut this text: 100000 of 100001 bytes are shown', $this->prompt()->textFor($this->sentBack('5', $longest.'b')));
    }

    private function prompt(): MaintainerPrompt
    {
        return new MaintainerPrompt(new PromptCut(new Fence()));
    }

    private function sentBack(string $number, string $note): SentBackPullRequest
    {
        return new SentBackPullRequest(new ListedHead('widget', 'MARKER-PULL-'.$number, 'MARKER-HEAD-'.$number), $note);
    }
}
