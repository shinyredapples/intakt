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
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\UserMessage;
use Symfony\Component\Uid\UuidV7;

#[CoversClass(ReviewerPrompt::class)]
#[UsesClass(ReviewBrief::class)]
#[UsesClass(ChangeUnderReview::class)]
#[UsesClass(ReviewerConversation::class)]
#[UsesClass(Checkout::class)]
#[UsesClass(Fence::class)]
#[UsesClass(FencedText::class)]
#[UsesClass(PromptAssembly::class)]
#[UsesClass(PromptCut::class)]
#[UsesClass(VerdictParser::class)]
#[UsesClass(ReviewerMemory::class)]
#[UsesClass(DiffPaths::class)]
final class ReviewerPromptDecisionsTest extends TestCase
{
    private const string TASK = "Part 1 of 2 of #4935.\n\nAdd the Cart::total method.\n\n## Decisions\n\n1. The checkout page that calls Cart::total moves to #4991, part 2 of this split.\n2. Rounding stays as it is.";

    public function testTheTaskDecisionsThatMoveWorkToASuccessorReachTheReviewerInsideTheTaskFence(): void
    {
        $taskMessage = $this->promptFor(self::TASK)->getMessages()[1];

        self::assertInstanceOf(UserMessage::class, $taskMessage);
        self::assertMatchesRegularExpression('/<<<UNTRUSTED task (fence-\S+)>>>\n.*## Decisions\n\n1\. The checkout page that calls Cart::total moves to #4991, part 2 of this split\..*\n<<<END \1>>>/s', (string) $taskMessage->asText());
    }

    public function testTheReviewerIsToldThatADecisionNamingASuccessorIssueSetsTheAcceptedScope(): void
    {
        $system = $this->systemOf($this->promptFor(self::TASK));

        self::assertStringContainsString('when a Decisions section of the task text moves a piece of work out of this task to a successor issue it names by number, that work is accepted scope of the successor: do not report its absence as a finding, and put a note in "follow_ups" that names the successor issue and the work', $system);
        self::assertStringContainsString('A decision that names no successor issue, or only promises the work for later, moves nothing.', $system);
    }

    public function testTheReviewerIsToldToRaiseTheFindingWhenTheDiffChangesTheBoundary(): void
    {
        $system = $this->systemOf($this->promptFor(self::TASK));

        self::assertStringContainsString('Report the finding all the same when the diff changes that boundary: it does part of the moved work, adds the production caller the decision left to the successor, or removes or changes the link to the successor.', $system);
    }

    public function testAnOpenFindingTheDecisionsMoveIsResolvedWithAFollowUpNoteWhileTheBoundaryHolds(): void
    {
        $system = $this->systemOf($this->promptFor(self::TASK));

        self::assertStringContainsString('An open finding that the task\'s decisions move to a named successor issue goes under "resolved" with a note in "follow_ups" that names the successor, while the diff leaves that boundary as it was; hold it again only when the diff changed the boundary.', $system);
    }

    private function promptFor(string $task): MessageBag
    {
        $brief = new ReviewBrief(new ChangeUnderReview('alpha', $task, "diff --git a/src/Cart.php b/src/Cart.php\n"), [], 1);

        return RemembersNothing::prompt()->messagesFor(new ReviewerConversation('You review.', new UuidV7()), $brief, new Checkout(__DIR__));
    }

    private function systemOf(MessageBag $bag): string
    {
        return (string) $bag->getSystemMessage()?->getContent();
    }
}
