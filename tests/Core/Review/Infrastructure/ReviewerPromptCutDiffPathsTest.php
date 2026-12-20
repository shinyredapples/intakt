<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\Infrastructure;

use Intakt\Core\Git\Contract\Paths;
use Intakt\Core\Review\Contract\ChangeUnderReview;
use Intakt\Core\Review\Contract\Checkout;
use Intakt\Core\Review\Contract\Fence;
use Intakt\Core\Review\Contract\FencedText;
use Intakt\Core\Review\Contract\PromptAssembly;
use Intakt\Core\Review\Contract\PromptCut;
use Intakt\Core\Review\Contract\ReviewBrief;
use Intakt\Core\Review\Contract\ReviewerConversation;
use Intakt\Core\Review\Contract\UntrustedSource;
use Intakt\Core\Review\Contract\VerdictParser;
use Intakt\Core\Review\Infrastructure\ChangedFileLists;
use Intakt\Core\Review\Infrastructure\DiffPaths;
use Intakt\Core\Review\Infrastructure\ReviewerPrompt;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Message\UserMessage;
use Symfony\Component\Uid\UuidV7;

#[CoversClass(ReviewerPrompt::class)]
#[CoversClass(ChangedFileLists::class)]
#[UsesClass(ReviewBrief::class)]
#[UsesClass(ChangeUnderReview::class)]
#[UsesClass(ReviewerConversation::class)]
#[UsesClass(PromptCut::class)]
#[UsesClass(VerdictParser::class)]
#[UsesClass(Fence::class)]
#[UsesClass(FencedText::class)]
#[UsesClass(UntrustedSource::class)]
#[UsesClass(PromptAssembly::class)]
#[UsesClass(Checkout::class)]
#[UsesClass(DiffPaths::class)]
#[UsesClass(Paths::class)]
final class ReviewerPromptCutDiffPathsTest extends TestCase
{
    private const string CUT_NOTE = 'Intakt cut this text';

    public function testAListThatFillsTheCeilingExactlyReachesTheReviewerAsOneUncutList(): void
    {
        $paths = $this->pathsWhoseListIs(PromptCut::CEILING_BYTES);

        $lists = $this->pathListMessagesFor($paths);

        self::assertCount(1, $lists);
        self::assertStringNotContainsString(self::CUT_NOTE, $lists[0]);
        self::assertStringContainsString('"'.array_last($paths).'"]', $lists[0]);
    }

    public function testAListOneByteOverTheCeilingIsSplitSoTheLastRequiredPathReachesTheReviewer(): void
    {
        $paths = $this->pathsWhoseListIs(PromptCut::CEILING_BYTES + 1);

        $lists = $this->pathListMessagesFor($paths);

        self::assertCount(2, $lists);
        self::assertStringNotContainsString(self::CUT_NOTE, implode("\n", $lists));
        self::assertStringStartsWith(ReviewerPrompt::CUT_DIFF_FILES_CONTINUED, $lists[1]);
        self::assertStringContainsString('["'.array_last($paths).'"]', $lists[1]);
    }

    public function testEveryRequiredPathReachesTheReviewerExactlyOnce(): void
    {
        $paths = $this->pathsWhoseListIs(3 * PromptCut::CEILING_BYTES);

        $shown = implode("\n", $this->pathListMessagesFor($paths));

        self::assertSame([], array_values(array_filter($paths, static fn (string $path): bool => 1 !== substr_count($shown, '"'.$path.'"'))));
    }

    // Each path is 96 bytes, 99 in the list with its quotes and comma, and the last one fills the rest, because the boundary tests need the list's length to the byte.
    /**
     * @return list<string>
     */
    private function pathsWhoseListIs(int $bytes): array
    {
        $count = intdiv($bytes, 99) - 1;
        $paths = array_map(static fn (int $index): string => sprintf('src/%092d', $index), range(1, $count));
        $rest = $bytes - (2 + $count * 99) - 2;

        return [...$paths, 'src/last'.str_repeat('x', $rest - 8)];
    }

    /**
     * @param list<string> $paths
     *
     * @return list<string>
     */
    private function pathListMessagesFor(array $paths): array
    {
        $diff = implode('', array_map(static fn (string $path): string => sprintf("diff --git a/%1\$s b/%1\$s\n--- a/%1\$s\n+++ b/%1\$s\n", $path), $paths));
        $prompt = new ReviewerPrompt(new Fence(), new PromptCut(new Fence()), new VerdictParser())->withEveryChangedFileReadCounted();
        $messages = $prompt->messagesFor(new ReviewerConversation('Review it.', new UuidV7()), new ReviewBrief(new ChangeUnderReview('alpha', 'Add a cart.', $diff), [], 1), new Checkout(__DIR__));
        $texts = array_map(static fn (object $message): string => $message instanceof UserMessage ? (string) $message->asText() : '', $messages->getMessages());

        return array_values(array_filter($texts, static fn (string $text): bool => str_starts_with($text, ReviewerPrompt::CUT_DIFF_APPROVAL_AFTER_EVERY_CHANGED_FILE_READ) || str_starts_with($text, ReviewerPrompt::CUT_DIFF_FILES_CONTINUED)));
    }
}
