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

        self::assertStringContainsString('when a Decisions section of the task text moves a piece of work out of this task to a successor issue it names by number, the absence of that work is accepted scope of the successor: do not report the absence as a finding, and put a note in "follow_ups" that names the successor issue and the work', $system);
        self::assertStringContainsString('A decision that names no successor issue, or only promises the work for later, moves nothing.', $system);
    }

    public function testTheReviewerIsToldThatADeferredFixNeverExcusesADefectInTheCode(): void
    {
        $system = $this->systemOf($this->promptFor(self::TASK));

        self::assertStringContainsString('This covers only work that is missing, never a defect in the code the change adds or touches: a bug, a security or data-loss risk or a broken behavior stays a finding until the code is fixed, also when a decision defers its fix to a successor.', $system);
    }

    public function testTheReviewerIsToldToJudgeTheWorkByTheOrdinaryRulesWhenTheDiffChangesTheBoundary(): void
    {
        $system = $this->systemOf($this->promptFor(self::TASK));

        self::assertStringContainsString('When the diff changes that boundary (it does part of the moved work, adds the production caller the decision left to the successor, or removes or changes the link to the successor), the exception no longer applies: judge that work by the ordinary rules and report only the problems that remain; a caller the diff now adds answers the missing-caller rule.', $system);
    }

    public function testAnOpenFindingAboutOnlyMovedWorkIsResolvedWithAFollowUpNoteWhileTheBoundaryHolds(): void
    {
        $system = $this->systemOf($this->promptFor(self::TASK));

        self::assertStringContainsString('An open finding that is only about the absence of work the task\'s decisions move to a named successor issue goes under "resolved" with a note in "follow_ups" that names the successor, while the diff leaves that boundary as it was; when the diff changed the boundary, judge it again by the ordinary rules.', $system);
    }

    public function testAnOpenFindingAboutADefectStaysOpenWhateverTheDecisionsDefer(): void
    {
        $system = $this->systemOf($this->promptFor(self::TASK));

        self::assertStringContainsString('An open finding about a defect in the code stays open until the code is fixed, whatever the decisions defer.', $system);
    }

    public function testTheReviewerIsToldThatIntaktLowersARepeatedMovedClaimItself(): void
    {
        $system = $this->systemOf($this->promptFor(self::TASK));

        self::assertStringContainsString('Intakt itself lowers to P3 a missing-caller finding on a symbol an earlier round recorded that claim for, under a new id or the open id of that claim and at any line, while a decision still moves the caller of that symbol to the successor and the diff adds no production caller.', $system);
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
