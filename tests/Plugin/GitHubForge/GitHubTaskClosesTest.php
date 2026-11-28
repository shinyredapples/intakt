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
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubMoments;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubTaskCloses;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubTaskComments;
use Intakt\Plugin\GitHubForge\Infrastructure\IssueReopenings;
use Intakt\Plugin\GitHubForge\Infrastructure\PartIssueCalls;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(GitHubTaskCloses::class)]
#[UsesClass(GitHubTaskComments::class)]
#[UsesClass(GitHubIssueComments::class)]
#[UsesClass(PartIssueCalls::class)]
#[UsesClass(IssueReopenings::class)]
#[UsesClass(GitHubMoments::class)]
#[UsesClass(IssueComment::class)]
#[UsesClass(KeyedComment::class)]
#[UsesClass(TaskIssue::class)]
final class GitHubTaskClosesTest extends TestCase
{
    private const string TEXT = 'All parts are closed (#201, #202), so this umbrella is closed.';
    private const string STORED = self::TEXT."\n\n<!-- intakt:once umbrella-closed -->";
    // The moment `ScriptedIssue` stamps on every comment, because a reopening counts only when it is later than the comment.
    private const string COMMENTED = '2026-11-25T10:00:00Z';
    private const string AFTER_THE_COMMENT = '2026-11-25T10:00:01Z';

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
        $issue->reopenedAt(self::AFTER_THE_COMMENT);

        $outcome = $this->close($issue);

        self::assertSame([CloseOutcome::Reopened, [self::STORED], 1], [$outcome, $issue->posted(), count($issue->changes)]);
    }

    public function testAnUmbrellaAPersonReopenedInTheSecondOfItsCloseIsLeftOpen(): void
    {
        $issue = new ScriptedIssue();
        $this->close($issue);
        $issue->reopenedAt(self::COMMENTED);

        $outcome = $this->close($issue);

        self::assertSame([CloseOutcome::Reopened, [self::STORED], 1], [$outcome, $issue->posted(), count($issue->changes)]);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function reopeningsNoLaterThanTheComment(): iterable
    {
        yield 'an hour before the comment' => ['2026-11-25T09:00:00Z'];
        yield 'in the second of the comment' => [self::COMMENTED];
    }

    #[DataProvider('reopeningsNoLaterThanTheComment')]
    public function testARefusedCloseOfAnIssueAPersonReopenedEarlierIsRetriedOnTheNextRun(string $reopened): void
    {
        $issue = new ScriptedIssue();
        $issue->reopenedAt($reopened);
        $issue->closeRefusal = 503;
        try {
            $this->close($issue);
            self::fail('A close answered with 503 was reported as done.');
        } catch (ForgeWriteFailed) {
            self::assertSame([[self::STORED], []], [$issue->posted(), $issue->changes]);
        }

        $issue->closeRefusal = null;
        $retried = $this->close($issue);

        self::assertSame([CloseOutcome::Closed, [self::STORED], 1], [$retried, $issue->posted(), count($issue->changes)]);
    }

    public function testAnIssueReopenedBeforeAndAgainAfterTheCommentIsLeftOpen(): void
    {
        $issue = new ScriptedIssue();
        $issue->reopenedAt('2026-11-25T09:00:00Z');
        $this->close($issue);
        $issue->reopenedAt(self::AFTER_THE_COMMENT);

        self::assertSame(CloseOutcome::Reopened, $this->close($issue));
    }

    public function testAReopenedIssueWhoseEventsCannotBeReadIsNeitherClosedNorCalledReopened(): void
    {
        $issue = new ScriptedIssue();
        $this->close($issue);
        $issue->reopenedAt(self::AFTER_THE_COMMENT);
        $issue->events = [['event' => 'reopened']];

        $this->expectExceptionObject(new ForgeReadFailed('GitHub listed an event without its kind or time.'));
        try {
            $this->close($issue);
        } finally {
            self::assertCount(1, $issue->changes);
        }
    }

    public function testAPartGitHubAnswersWithARedirectIsNotReadWhereTheRedirectLeads(): void
    {
        $issue = new ScriptedIssue();
        $issue->movedAway = [201];

        $this->expectExceptionObject(new ForgeReadFailed('GitHub answered 301 to a read of /repos/acme/widget/issues/201.'));

        $issue->closes()->isClosedHere(ScriptedIssue::PROJECT, 201);
    }

    public function testAReopenedIssueWithoutTheCloseCommentIsClosed(): void
    {
        $issue = new ScriptedIssue();
        $issue->reopenedAt(self::AFTER_THE_COMMENT);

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
