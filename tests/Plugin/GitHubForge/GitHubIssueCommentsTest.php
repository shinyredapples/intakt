<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubForge;

use Intakt\Plugin\Forge\Contract\ForgeCredentialsRefused;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\GitHubForge\Contract\WrittenComment;
use Intakt\Plugin\GitHubForge\Domain\CiFinding;
use Intakt\Plugin\GitHubForge\Domain\CiScanResult;
use Intakt\Plugin\GitHubForge\Domain\HeldChange;
use Intakt\Plugin\GitHubForge\Domain\IssueComment;
use Intakt\Plugin\GitHubForge\Domain\PushRequest;
use Intakt\Plugin\GitHubForge\Domain\TaskIssue;
use Intakt\Plugin\GitHubForge\Domain\WorkflowFinding;
use Intakt\Plugin\GitHubForge\Domain\WorkflowRisk;
use Intakt\Plugin\GitHubForge\Domain\WorkflowSide;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubIssueComments;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(GitHubIssueComments::class)]
#[UsesClass(IssueComment::class)]
#[UsesClass(TaskIssue::class)]
final class GitHubIssueCommentsTest extends TestCase
{
    public function testEveryPageIsReadWithEachCommentsAuthorAndWhetherItWasEditedOrPostedByThisApp(): void
    {
        $issue = new ScriptedIssue();
        foreach (range(1, 100) as $number) {
            $issue->byPerson('Comment '.$number, 'someone');
        }
        $issue->editedByOwner('approve abc');
        $issue->comments()->post(ScriptedIssue::task(), 'The request.');

        $comments = $issue->comments()->of(ScriptedIssue::task());

        self::assertCount(102, $comments);
        self::assertEquals(new IssueComment('owner', true, '2026-11-25T10:05:00Z', false, 'approve abc', '2026-11-25T10:00:00Z'), $comments[100]);
        self::assertEquals(new IssueComment('intakt[bot]', false, null, true, 'The request.', '2026-11-25T10:00:00Z'), $comments[101]);
        self::assertContains('GET https://api.github.com/repos/acme/widget/issues/7/comments?per_page=100&page=2', $issue->requests);
    }

    public function testTheCommentsWrittenOnAnIssueComeWithTheirAuthorsAndText(): void
    {
        $issue = new ScriptedIssue();
        $issue->byPerson('Waits for #3', 'ana');
        $issue->byPerson('Waits for #4', 'mallory');

        $comments = $issue->comments()->writtenOn(ScriptedIssue::PROJECT, ScriptedIssue::NUMBER);

        self::assertEquals([new WrittenComment('ana', true, false, 'Waits for #3'), new WrittenComment('mallory', true, false, 'Waits for #4')], $comments);
    }

    public function testACommentWrittenThroughAnotherAppIsNeitherThePersonsNorThisApps(): void
    {
        $issue = new ScriptedIssue();
        $issue->byOwnerThroughAnApp('Waits for #1', 999);

        $comments = $issue->comments()->writtenOn(ScriptedIssue::PROJECT, ScriptedIssue::NUMBER);

        self::assertEquals([new WrittenComment('owner', false, false, 'Waits for #1')], $comments);
    }

    public function testACommentAnotherAppPostedWithAPersonsTokenIsNotByAPerson(): void
    {
        $issue = new ScriptedIssue();
        $issue->byOwnerThroughAnApp('approve abc', 999);

        $comments = $issue->comments()->of(ScriptedIssue::task());

        self::assertEquals([new IssueComment('owner', false, null, false, 'approve abc', '2026-11-25T10:00:00Z')], $comments);
    }

    public function testAnIssueWithMoreCommentsThanThirtyFullPagesFailsTheRead(): void
    {
        $issue = new ScriptedIssue();
        foreach (range(1, 3000) as $number) {
            $issue->byPerson('Comment '.$number);
        }

        $this->expectExceptionObject(new ForgeReadFailed('The issue holds more comments than this forge reads.'));

        $issue->comments()->of(ScriptedIssue::task());
    }

    public function testACommentWithoutItsAuthorFailsTheRead(): void
    {
        $issue = new ScriptedIssue();
        $issue->comments[] = ['body' => 'approve abc', 'created_at' => 'x', 'updated_at' => 'x'];

        $this->expectExceptionObject(new ForgeReadFailed('GitHub listed a comment without its author, text or times.'));

        $issue->comments()->of(ScriptedIssue::task());
    }

    public function testARefusedReadSaysTheCredentialsWereRefused(): void
    {
        $issue = new ScriptedIssue();
        $issue->refusal = 401;

        try {
            $issue->comments()->of(ScriptedIssue::task());
            self::fail('A refused read must fail.');
        } catch (ForgeReadFailed $failed) {
            self::assertSame('GitHub answered 401 to a read of the comments.', $failed->getMessage());
            self::assertInstanceOf(ForgeCredentialsRefused::class, $failed->getPrevious());
        }
    }

    public function testARefusedPostFails(): void
    {
        $issue = new ScriptedIssue();
        $issue->refusal = 422;

        $this->expectExceptionObject(new ForgeWriteFailed('GitHub answered 422 to a write.'));

        $issue->comments()->post(ScriptedIssue::task(), 'The request.');
    }

    public function testAPostStoredByteForByteWithThisAppsMarkAndUneditedSucceeds(): void
    {
        $issue = new ScriptedIssue();

        $issue->comments()->post(ScriptedIssue::task(), "The request.\r\n```diff\r\n+a\r\n```\n");

        self::assertSame(["The request.\r\n```diff\r\n+a\r\n```\n"], $issue->posted());
    }

    public function testACommentPutsAnotherProjectsReferenceInBackticksAndIsConfirmedAgainstThatText(): void
    {
        $issue = new ScriptedIssue();

        $issue->comments()->post(ScriptedIssue::task(), 'Waits for symfony/symfony#68358, see #12.');

        self::assertSame(['Waits for `symfony/symfony#68358`, see #12.'], $issue->posted());
    }

    public function testACommentLineThatOptsInToItsUpstreamLinkIsPostedUnchanged(): void
    {
        $issue = new ScriptedIssue();
        $body = 'Reported as symfony/symfony#68358 <!-- upstream-link: reply for its maintainers -->';

        $issue->comments()->post(ScriptedIssue::task(), $body);

        self::assertSame([$body], $issue->posted());
    }

    // Unchanged, because a later run finds the push request only by the exact text it built.
    public function testAPushRequestWhoseDiffNamesAnotherProjectsReferenceIsPostedUnchanged(): void
    {
        $issue = new ScriptedIssue();
        $finding = new CiFinding(WorkflowSide::Main, '.github/workflows/ci.yml', new WorkflowFinding(WorkflowRisk::Unreadable, 9, 'the runner comes from symfony/ai@0123456'));
        $request = new PushRequest()->for(new HeldChange(str_repeat('a', 40), "+++ b/ci.yml\n+# ```\n+# symfony/symfony#68358\n+# https://github.com/symfony/ai/pull/12\n"), new CiScanResult([$finding], ['bin/check']));

        $issue->comments()->post(ScriptedIssue::task(), $request);

        self::assertSame([$request], $issue->posted());
    }

    #[TestWith(['approve '])]
    #[TestWith(['changes '])]
    public function testACommentThatIsAnOwnersDecisionIsNeverSent(string $command): void
    {
        $issue = new ScriptedIssue();

        try {
            $issue->comments()->post(ScriptedIssue::task(), $command.str_repeat('a', 40));
            self::fail('An owner\'s decision must not be posted.');
        } catch (ForgeWriteFailed $refused) {
            self::assertStringStartsWith('The text is an owner\'s decision on a head', $refused->getMessage());
        }

        self::assertSame([], $issue->requests);
    }

    public function testACommentThatCannotBeReadForReferencesIsNotPosted(): void
    {
        $issue = new ScriptedIssue();

        try {
            $issue->comments()->post(ScriptedIssue::task(), UnrepairableReference::text());
            self::fail('A text that cannot be repaired must not be posted.');
        } catch (ForgeWriteFailed $failed) {
            self::assertStringStartsWith('The text could not be read for references to other projects, so it is not posted', $failed->getMessage());
        }

        self::assertSame([], $issue->requests);
    }

    public function testAPostGitHubStoresWithoutThisAppsMarkFails(): void
    {
        $issue = new ScriptedIssue();
        $issue->storedOtherwise = ['performed_via_github_app' => null];

        $this->expectExceptionObject(new ForgeWriteFailed('GitHub stored the comment without this App\'s mark, so no run would find it as the request.'));

        $issue->comments()->post(ScriptedIssue::task(), 'The request.');
    }

    public function testAPostGitHubStoresWithOtherTextFails(): void
    {
        $issue = new ScriptedIssue();
        $issue->storedOtherwise = ['body' => "The request.\n"];

        $this->expectExceptionObject(new ForgeWriteFailed('GitHub stored other text than was posted, so no run would match it with the request.'));

        $issue->comments()->post(ScriptedIssue::task(), "The request.\r\n");
    }

    public function testAPostGitHubStoresWithAChangeTimeApartFromItsPostTimeFails(): void
    {
        $issue = new ScriptedIssue();
        $issue->storedOtherwise = ['updated_at' => '2026-11-25T10:00:01Z'];

        $this->expectExceptionObject(new ForgeWriteFailed('GitHub stored the comment with a change time apart from its post time, so every run would read it as edited.'));

        $issue->comments()->post(ScriptedIssue::task(), 'The request.');
    }

    public function testAPostAnsweredWithoutTheStoredCommentFails(): void
    {
        $issue = new ScriptedIssue();
        $issue->storedOtherwise = ['user' => null];

        $this->expectExceptionObject(new ForgeWriteFailed('GitHub answered the post without the comment it stored: GitHub listed a comment without its author, text or times.'));

        $issue->comments()->post(ScriptedIssue::task(), 'The request.');
    }

    public function testAProjectWithoutAGitHubRepositoryPostsNothing(): void
    {
        $issue = new ScriptedIssue();

        $this->expectExceptionObject(new ForgeWriteFailed('Project "other" has no GitHub repository in its watch section.'));

        $issue->comments()->post(new TaskIssue('other', ScriptedIssue::NUMBER), 'The request.');
    }

    public function testAnIssueNumberBelowOneIsRefusedBeforeAnyCall(): void
    {
        $issue = new ScriptedIssue();

        try {
            $issue->comments()->of(new TaskIssue(ScriptedIssue::PROJECT, 0));
            self::fail('Issue 0 must be refused.');
        } catch (ForgeReadFailed $failed) {
            self::assertSame('0 is no issue number.', $failed->getMessage());
            self::assertSame([], $issue->requests);
        }
    }
}
