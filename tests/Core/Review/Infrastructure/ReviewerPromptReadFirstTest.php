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
use Intakt\Core\Review\Contract\VerdictParser;
use Intakt\Core\Review\Infrastructure\DiffPaths;
use Intakt\Core\Review\Infrastructure\ReviewerMemory;
use Intakt\Core\Review\Infrastructure\ReviewerPrompt;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Message\UserMessage;
use Symfony\Component\Uid\UuidV7;

#[CoversClass(ReviewerPrompt::class)]
#[UsesClass(ReviewBrief::class)]
#[UsesClass(Fence::class)]
#[UsesClass(FencedText::class)]
#[UsesClass(PromptAssembly::class)]
#[UsesClass(PromptCut::class)]
#[UsesClass(VerdictParser::class)]
#[UsesClass(ReviewerMemory::class)]
#[UsesClass(DiffPaths::class)]
final class ReviewerPromptReadFirstTest extends TestCase
{
    public function testARetryAfterAnUnreadApprovalEndsWithTheNoticeToReadFirst(): void
    {
        $texts = $this->userTexts(new ReviewerConversation(
            'Look at it.',
            new UuidV7(),
            askedAgain: true,
            askedToReadFirst: true,
        ));

        self::assertSame(ReviewerPrompt::READ_BEFORE_APPROVING, array_last($texts));
    }

    public function testAFirstTryCarriesNoNoticeToReadFirst(): void
    {
        $texts = $this->userTexts(new ReviewerConversation('Look at it.', new UuidV7()));

        self::assertNotContains(ReviewerPrompt::READ_BEFORE_APPROVING, $texts);
    }

    public function testARetryAfterAnUncitedApprovalEndsWithTheNoticeToCiteAChangedLine(): void
    {
        $texts = $this->userTexts(new ReviewerConversation('Look at it.', new UuidV7())->askedAgainAs(new UuidV7())->toldToCite());

        self::assertSame(ReviewerPrompt::CITE_BEFORE_APPROVING, array_last($texts));
        self::assertNotContains(ReviewerPrompt::READ_BEFORE_APPROVING, $texts);
    }

    public function testAFirstTryCarriesNoNoticeToCite(): void
    {
        $texts = $this->userTexts(new ReviewerConversation('Look at it.', new UuidV7()));

        self::assertNotContains(ReviewerPrompt::CITE_BEFORE_APPROVING, $texts);
    }

    /**
     * @return list<?string>
     */
    private function userTexts(ReviewerConversation $conversation): array
    {
        $brief = new ReviewBrief(new ChangeUnderReview('alpha', 'Add a cart.', "diff --git a/src/A.php b/src/A.php\n"), [], 1);
        $messages = RemembersNothing::prompt()->messagesFor($conversation, $brief, new Checkout(__DIR__));

        return array_values(array_map(static fn (UserMessage $message): ?string => $message->asText(), array_filter($messages->getMessages(), static fn (object $message): bool => $message instanceof UserMessage)));
    }
}
