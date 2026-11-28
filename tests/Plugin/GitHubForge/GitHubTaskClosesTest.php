<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubForge;

use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\GitHubForge\Contract\CloseOutcome;
use Intakt\Plugin\GitHubForge\Contract\KeyedComment;
use Intakt\Plugin\GitHubForge\Domain\IssueComment;
use Intakt\Plugin\GitHubForge\Domain\TaskIssue;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubIssueComments;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubTaskCloses;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubTaskComments;
use Intakt\Plugin\GitHubForge\Infrastructure\PartIssueCalls;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(GitHubTaskCloses::class)]
#[UsesClass(GitHubTaskComments::class)]
#[UsesClass(GitHubIssueComments::class)]
#[UsesClass(PartIssueCalls::class)]
#[UsesClass(IssueComment::class)]
#[UsesClass(KeyedComment::class)]
#[UsesClass(TaskIssue::class)]
final class GitHubTaskClosesTest extends TestCase
{
    private const string TEXT = 'All parts are closed (#201, #202), so this umbrella is closed.';
    private const string STORED = self::TEXT."\n\n<!-- intakt:once umbrella-closed -->";

    public function testClosingAnUmbrellaPostsOneKeyedCommentThenClosesItAsCompleted(): void
    {
        $issue = new ScriptedIssue();

        $this->close($issue);

        self::assertSame([self::STORED], $issue->posted());
        self::assertSame([['state' => 'closed', 'state_reason' => 'completed']], $issue->changes);
        self::assertSame('PATCH https://api.github.com/repos/acme/widget/issues/7', array_last($issue->requests));
    }

    public function testAFailedCloseIsRetriedWithoutASecondComment(): void
    {
        $issue = new ScriptedIssue();
        $issue->closeRefusal = 502;
        try {
            $this->close($issue);
            self::fail('A close answered with 502 was reported as done.');
        } catch (ForgeWriteFailed $failed) {
            self::assertSame('GitHub answered 502 to a write.', $failed->getMessage());
        }

        $issue->closeRefusal = null;
        $this->close($issue);

        self::assertSame([self::STORED], $issue->posted());
        self::assertSame('closed', $issue->state);
    }

    public function testCommentsThatCannotBeReadCloseNothing(): void
    {
        $issue = new ScriptedIssue();
        $issue->refusal = 500;

        $this->expectException(ForgeReadFailed::class);
        try {
            $this->close($issue);
        } finally {
            self::assertSame([], $issue->changes);
        }
    }

    public function testAnAnswerThatDoesNotShowTheIssueClosedFailsTheClose(): void
    {
        $issue = new ScriptedIssue();
        $issue->answeredState = 'open';

        $this->expectExceptionObject(new ForgeWriteFailed('GitHub answered the close of #7 without that issue closed.'));

        $this->close($issue);
    }

    public function testAnOverlappingCloseThatStartsBetweenTheReadAndThePostPostsNoSecondComment(): void
    {
        $issue = new ScriptedIssue();
        $overlapping = null;
        $issue->whileCommentsAreRead = function () use ($issue, &$overlapping): void {
            $overlapping = $this->close($issue);
        };

        $first = $this->close($issue);

        self::assertSame([[self::STORED], CloseOutcome::Closed, CloseOutcome::Busy], [$issue->posted(), $first, $overlapping]);
    }

    public function testAnUmbrellaAPersonReopenedAfterItsCloseIsLeftOpen(): void
    {
        $issue = new ScriptedIssue();
        $this->close($issue);
        $issue->issueAnswers[ScriptedIssue::NUMBER] = '{"number":7,"state":"open","state_reason":"reopened","repository_url":"https://api.github.com/repos/acme/widget"}';

        $outcome = $this->close($issue);

        self::assertSame([CloseOutcome::Reopened, [self::STORED], 1], [$outcome, $issue->posted(), count($issue->changes)]);
    }

    public function testAReopenedIssueWithoutTheCloseCommentIsClosed(): void
    {
        $issue = new ScriptedIssue();
        $issue->issueAnswers[ScriptedIssue::NUMBER] = '{"number":7,"state":"open","state_reason":"reopened","repository_url":"https://api.github.com/repos/acme/widget"}';

        self::assertSame(CloseOutcome::Closed, $this->close($issue));
        self::assertSame([self::STORED], $issue->posted());
    }

    public function testAClosedIssueOfTheProjectsRepositoryIsClosedHere(): void
    {
        $issue = new ScriptedIssue();

        self::assertTrue($issue->closes()->isClosedHere(ScriptedIssue::PROJECT, 201));
        self::assertSame(['GET https://api.github.com/repos/acme/widget/issues/201'], $issue->requests);
    }

    public function testAnOpenIssueIsNotClosedHere(): void
    {
        $issue = new ScriptedIssue();
        $issue->issueAnswers[201] = '{"number":201,"state":"open","repository_url":"https://api.github.com/repos/acme/widget"}';

        self::assertFalse($issue->closes()->isClosedHere(ScriptedIssue::PROJECT, 201));
    }

    public function testAnIssueTransferredToAnotherRepositoryIsNotClosedHereThoughItIsClosedThere(): void
    {
        $issue = new ScriptedIssue();
        // Answered from elsewhere, because GitHub follows a transferred issue to where it lives now, under that repository's number.
        $issue->issueAnswers[201] = '{"number":201,"state":"closed","repository_url":"https://api.github.com/repos/acme/gadget"}';
        $issue->issueAnswers[202] = '{"number":5,"state":"closed","repository_url":"https://api.github.com/repos/acme/widget"}';

        self::assertSame([false, false], [$issue->closes()->isClosedHere(ScriptedIssue::PROJECT, 201), $issue->closes()->isClosedHere(ScriptedIssue::PROJECT, 202)]);
    }

    public function testTheRepositoryIsComparedWithoutRegardToCase(): void
    {
        $issue = new ScriptedIssue();
        $issue->issueAnswers[201] = '{"number":201,"state":"closed","repository_url":"https://api.github.com/repos/Acme/Widget"}';

        self::assertTrue($issue->closes()->isClosedHere(ScriptedIssue::PROJECT, 201));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function answersThatAreNoIssue(): iterable
    {
        yield 'not JSON' => ['<html>'];
        yield 'a list' => ['[]'];
        yield 'without a state' => ['{"number":201,"repository_url":"https://api.github.com/repos/acme/widget"}'];
        yield 'a pull request' => ['{"number":201,"state":"closed","repository_url":"https://api.github.com/repos/acme/widget","pull_request":{}}'];
    }

    #[DataProvider('answersThatAreNoIssue')]
    public function testAnAnswerThatIsNoIssueFailsTheRead(string $answer): void
    {
        $issue = new ScriptedIssue();
        $issue->issueAnswers[201] = $answer;

        $this->expectException(ForgeReadFailed::class);

        $issue->closes()->isClosedHere(ScriptedIssue::PROJECT, 201);
    }

    public function testAReadGitHubRefusesFailsTheRead(): void
    {
        $issue = new ScriptedIssue();
        $issue->refusal = 500;

        $this->expectException(ForgeReadFailed::class);

        $issue->closes()->isClosedHere(ScriptedIssue::PROJECT, 201);
    }

    private function close(ScriptedIssue $issue): CloseOutcome
    {
        return $issue->closes()->closeAsCompleted(ScriptedIssue::PROJECT, ScriptedIssue::NUMBER, new KeyedComment(self::TEXT, 'umbrella-closed'));
    }
}
