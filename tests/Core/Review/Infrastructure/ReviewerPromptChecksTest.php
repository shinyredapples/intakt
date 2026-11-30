<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\Infrastructure;

use Intakt\Core\Review\Contract\ChangeUnderReview;
use Intakt\Core\Review\Contract\Checkout;
use Intakt\Core\Review\Contract\Fence;
use Intakt\Core\Review\Contract\FencedText;
use Intakt\Core\Review\Contract\PromptAssembly;
use Intakt\Core\Review\Contract\PromptCut;
use Intakt\Core\Review\Contract\ReviewBrief;
use Intakt\Core\Review\Contract\ReviewerConversation;
use Intakt\Core\Review\Contract\ReviewLane;
use Intakt\Core\Review\Contract\UntrustedSource;
use Intakt\Core\Review\Contract\VerdictParser;
use Intakt\Core\Review\Infrastructure\ReviewerPrompt;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\UuidV7;

#[CoversClass(ReviewerPrompt::class)]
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
final class ReviewerPromptChecksTest extends TestCase
{
    /**
     * @return iterable<string, array{ReviewLane}>
     */
    public static function lanes(): iterable
    {
        yield 'code' => [ReviewLane::Code];
        yield 'docs' => [ReviewLane::Docs];
    }

    #[DataProvider('lanes')]
    public function testTheReviewerIsToldNotToRunTheWholeCheckOrTestRunner(ReviewLane $lane): void
    {
        $system = $this->systemMessageOf($lane);

        self::assertStringContainsString('When Intakt builds the head, its check job checks it before the push and CI runs the whole check on the pushed head; a local change is checked by its author.', $system);
        self::assertStringContainsString('Never run the whole check or the whole test runner.', $system);
    }

    #[DataProvider('lanes')]
    public function testTheReviewerMayRunAProbeOrASingleTestFileToProveAFinding(ReviewLane $lane): void
    {
        self::assertStringContainsString('To prove a finding you may run a probe you wrote or a single test file, when your tools can run commands.', $this->systemMessageOf($lane));
    }

    #[DataProvider('lanes')]
    public function testTheReviewerIsToldToReadTheReportAndNotToPipeOrRepeatACheck(ReviewLane $lane): void
    {
        self::assertStringContainsString('When a check names a report file, read that file; never pipe a check through tail, head or grep, and never run a check again only because of a commit.', $this->systemMessageOf($lane));
    }

    public function testTheCodeReviewersAnswerRulesStillCloseItsInstructions(): void
    {
        self::assertStringEndsWith('Answer "approve" only when you found nothing that must change.', ReviewerPrompt::INSTRUCTIONS);
    }

    public function testTheDocsReviewersAnswerRulesStillCloseItsInstructions(): void
    {
        self::assertStringEndsWith('Answer "approve" only when you found nothing in the docs that must change.', ReviewerPrompt::TECHNICAL_WRITER_INSTRUCTIONS);
    }

    private function systemMessageOf(ReviewLane $lane): string
    {
        $prompt = new ReviewerPrompt(new Fence(), new PromptCut(new Fence()), new VerdictParser());
        $brief = new ReviewBrief(new ChangeUnderReview('alpha', 'Explain the cart.', "diff --git a/docs/user/cart.md b/docs/user/cart.md\n"), [], 1);

        return (string) $prompt->messagesFor(new ReviewerConversation('Review it.', new UuidV7(), lane: $lane), $brief, new Checkout(__DIR__))->getSystemMessage()?->getContent();
    }
}
