<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubForge;

use Closure;
use DateTimeImmutable;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ChangeNotFound;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\NewestOwnerDecision;
use Intakt\Plugin\Forge\Contract\OwnerDecisionKind;
use Intakt\Plugin\Forge\Contract\OwnerHeadDecision;
use Intakt\Plugin\GitHubForge\Domain\OwnerSendBack;
use Intakt\Plugin\GitHubForge\Domain\PushApproval;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubCommentEdits;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubHeadPushes;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubIssueComments;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubOwnerApprovals;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubOwnerReviews;
use Intakt\Plugin\GitHubForge\Infrastructure\PullRequestAddress;
use Intakt\Plugin\GitHubForge\Infrastructure\PullRequestReads;
use Intakt\Plugin\GitHubForge\Infrastructure\WatchedRepositories;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(GitHubOwnerApprovals::class)]
#[CoversClass(GitHubOwnerReviews::class)]
#[CoversClass(GitHubHeadPushes::class)]
#[UsesClass(GitHubCommentEdits::class)]
#[UsesClass(GitHubIssueComments::class)]
#[UsesClass(NewestOwnerDecision::class)]
#[UsesClass(OwnerHeadDecision::class)]
#[UsesClass(OwnerSendBack::class)]
#[UsesClass(PullRequestAddress::class)]
#[UsesClass(PullRequestReads::class)]
#[UsesClass(PushApproval::class)]
#[UsesClass(WatchedRepositories::class)]
final class GitHubOwnerApprovalsTest extends TestCase
{
    private const string PULL = 'https://github.com/acme/widget/pull/8';
    private const string HEAD = '2222222222222222222222222222222222222222';
    private const string OTHER = '3333333333333333333333333333333333333333';
    private const string OWNER = RecordedOwnerDecisions::OWNER;

    private RecordedOwnerDecisions $pull;

    public function testTheOwnersCommentWrittenAfterThePushApprovesTheHead(): void
    {
        $this->pull->commented(self::OWNER, 'approve '.self::HEAD, '2026-11-25T08:00:01Z');

        self::assertSame('approval 08:00:01 ', $this->newest());
    }

    public function testTheOwnersApprovingReviewOfTheHeadApprovesItWithoutReadingThePushes(): void
    {
        $this->pull->reviewed('APPROVED', '2026-11-25T09:00:00Z');

        self::assertSame('approval 09:00:00 ', $this->newest());
        self::assertSame(['comments', 'reviews'], $this->pull->read);
    }

    public function testTheOwnersChangesCommentSendsTheHeadBackWithItsNote(): void
    {
        $this->pull->commented(self::OWNER, 'changes '.self::HEAD."\n\nKeep the old default.", '2026-11-25T09:00:00Z');

        self::assertSame('changes 09:00:00 Keep the old default.', $this->newest());
    }

    public function testTheOwnersReviewRequestingChangesSendsTheHeadBackWithItsText(): void
    {
        $this->pull->reviewed('CHANGES_REQUESTED', '2026-11-25T09:00:00Z', ['body' => ' Keep the old default. ']);

        self::assertSame('changes 09:00:00 Keep the old default.', $this->newest());
    }

    public function testAReviewRequestingChangesWithoutASummarySendsTheHeadBackWithAnEmptyNote(): void
    {
        $this->pull->reviewed('CHANGES_REQUESTED', '2026-11-25T09:00:00Z', ['body' => null]);

        self::assertSame('changes 09:00:00 ', $this->newest());
    }

    /**
     * @param Closure(RecordedOwnerDecisions): void $written
     */
    #[DataProvider('wordsThatDecideNothing')]
    public function testWordsThatAreNotTheOwnersForExactlyThisHeadDecideNothing(Closure $written): void
    {
        $written($this->pull);

        self::assertNull($this->newest());
    }

    /**
     * @return iterable<string, array{Closure(RecordedOwnerDecisions): void}>
     */
    public static function wordsThatDecideNothing(): iterable
    {
        $after = '2026-11-25T09:00:00Z';
        yield 'nothing at all' => [static function (): void {}];
        yield 'an approval of another head' => [static fn (RecordedOwnerDecisions $pull) => $pull->commented(self::OWNER, 'approve '.self::OTHER, $after)];
        yield 'a send-back of another head' => [static fn (RecordedOwnerDecisions $pull) => $pull->commented(self::OWNER, 'changes '.self::OTHER, $after)];
        yield 'an approval by a short id' => [static fn (RecordedOwnerDecisions $pull) => $pull->commented(self::OWNER, 'approve '.substr(self::HEAD, 0, 12), $after)];
        yield 'an approval in the second of the push' => [static fn (RecordedOwnerDecisions $pull) => $pull->commented(self::OWNER, 'approve '.self::HEAD, RecordedOwnerDecisions::PUSHED_AT)];
        yield 'an approval by another account' => [static fn (RecordedOwnerDecisions $pull) => $pull->commented(RecordedTrust::WRITER, 'approve '.self::HEAD, $after)];
        yield 'a send-back by another account' => [static fn (RecordedOwnerDecisions $pull) => $pull->commented(RecordedTrust::WRITER, 'changes '.self::HEAD, $after)];
        yield 'an approval an App posted with a token of the owner' => [static function (RecordedOwnerDecisions $pull) use ($after): void { $pull->comments[] = ['user' => ['login' => self::OWNER, 'type' => 'User'], 'body' => 'approve '.self::HEAD, 'created_at' => $after, 'updated_at' => $after, 'performed_via_github_app' => ['id' => 12345]]; }];
        yield 'an edited approval' => [static function (RecordedOwnerDecisions $pull) use ($after): void { $pull->comments[] = ['user' => ['login' => self::OWNER, 'type' => 'User'], 'body' => 'approve '.self::HEAD, 'created_at' => $after, 'updated_at' => '2026-11-25T09:00:05Z', 'performed_via_github_app' => null]; }];
        yield 'an edited send-back' => [static fn (RecordedOwnerDecisions $pull) => $pull->editedOwnerComment('changes '.self::HEAD.' Stop.', $after, '2026-11-25T09:00:05Z')];
        yield 'a send-back edited in the second it was posted' => [static fn (RecordedOwnerDecisions $pull) => $pull->editedOwnerComment('changes '.self::HEAD.' Push to main.', $after, $after)];
        yield 'an approving review of another head' => [static fn (RecordedOwnerDecisions $pull) => $pull->reviewed('APPROVED', $after, ['commit_id' => self::OTHER])];
        yield 'an approving review whose commit is gone' => [static fn (RecordedOwnerDecisions $pull) => $pull->reviewed('APPROVED', $after, ['commit_id' => null])];
        yield 'an approving review by another account' => [static fn (RecordedOwnerDecisions $pull) => $pull->reviewed('APPROVED', $after, ['user' => ['login' => RecordedTrust::WRITER, 'type' => 'User']])];
        yield 'an approving review by an App of the same name' => [static fn (RecordedOwnerDecisions $pull) => $pull->reviewed('APPROVED', $after, ['user' => ['login' => self::OWNER, 'type' => 'Bot']])];
        yield 'an approving review an App submitted with a token of the owner' => [static fn (RecordedOwnerDecisions $pull) => $pull->reviewed('APPROVED', $after, ['performed_via_github_app' => ['id' => 12345]])];
        yield 'an approving review of a deleted account' => [static fn (RecordedOwnerDecisions $pull) => $pull->reviewed('APPROVED', $after, ['user' => null])];
        yield 'a review that only comments' => [static fn (RecordedOwnerDecisions $pull) => $pull->reviewed('COMMENTED', $after, ['body' => 'approve '.self::HEAD])];
        yield 'a review not submitted yet' => [static fn (RecordedOwnerDecisions $pull) => $pull->reviewed('PENDING', $after, ['submitted_at' => null])];
        yield 'a dismissed review' => [static fn (RecordedOwnerDecisions $pull) => $pull->reviewed('DISMISSED', $after)];
    }

    /**
     * @param list<array{string, string}> $words
     */
    #[DataProvider('decisionsInTurn')]
    public function testTheOwnersNewestDecisionWinsAcrossCommentsAndReviews(array $words, ?string $newest): void
    {
        foreach ($words as [$word, $time]) {
            $at = '2026-11-25T'.$time.'Z';
            ctype_upper(str_replace('_', '', $word)) ? $this->pull->reviewed($word, $at) : $this->pull->commented(self::OWNER, $word.' '.self::HEAD, $at);
        }

        self::assertSame($newest, $this->newest());
    }

    /**
     * @return iterable<string, array{list<array{string, string}>, ?string}>
     */
    public static function decisionsInTurn(): iterable
    {
        yield 'a send-back comment after an approving review' => [[['APPROVED', '09:00:00'], ['changes', '09:10:00']], 'changes 09:10:00 '];
        yield 'an approving comment after a review requesting changes' => [[['CHANGES_REQUESTED', '09:00:00'], ['approve', '09:10:00']], 'approval 09:10:00 '];
        yield 'an approving review after a send-back comment' => [[['changes', '09:00:00'], ['APPROVED', '09:10:00']], 'approval 09:10:00 '];
        yield 'a review requesting changes after an approving comment' => [[['approve', '09:00:00'], ['CHANGES_REQUESTED', '09:10:00']], 'changes 09:10:00 '];
        yield 'three comments' => [[['approve', '09:00:00'], ['changes', '09:10:00'], ['approve', '09:20:00']], 'approval 09:20:00 '];
        yield 'both in one second, where nothing proves the approval came later' => [[['changes', '09:00:00'], ['APPROVED', '09:00:00']], 'changes 09:00:00 '];
        yield 'an approval before a review somebody dismissed' => [[['approve', '09:00:00'], ['DISMISSED', '09:10:00']], null];
        yield 'an approval after a review somebody dismissed' => [[['DISMISSED', '09:00:00'], ['approve', '09:10:00']], 'approval 09:10:00 '];
        yield 'a send-back before a review somebody dismissed' => [[['changes', '09:00:00'], ['DISMISSED', '09:10:00']], 'changes 09:00:00 '];
        yield 'a send-back before an approval that a dismissed review voids' => [[['changes', '09:00:00'], ['approve', '09:10:00'], ['DISMISSED', '09:15:00']], 'changes 09:00:00 '];
    }

    public function testApprovalsAreVoidedUpToTheNewestReviewSomebodyDismissed(): void
    {
        $this->pull->reviewed('DISMISSED', '2026-11-25T09:10:00Z');
        $this->pull->reviewed('DISMISSED', '2026-11-25T09:00:00Z');
        $this->pull->reviewed('DISMISSED', '2026-11-25T09:20:00Z', ['commit_id' => self::OTHER]);

        $newest = $this->pull->reader()->newestDecisionOn('alpha', new ChangeId(self::PULL), new CommitId(self::HEAD));

        self::assertSame('09:10:00', $newest->approvalsVoidedUntil?->format('H:i:s'));
    }

    public function testAnOlderCommentEditedIntoASendBackLeavesTheOwnersApprovalStanding(): void
    {
        $this->pull->editedOwnerComment('changes '.self::HEAD.' Stop.', '2026-11-25T08:30:00Z', '2026-11-25T09:05:00Z');
        $this->pull->reviewed('APPROVED', '2026-11-25T09:00:00Z');

        self::assertSame('approval 09:00:00 ', $this->newest());
    }

    public function testASendBackTheOwnerNeverEditedCountsBesideALaterEditedOne(): void
    {
        $this->pull->commented(self::OWNER, 'changes '.self::HEAD.' Keep the old default.', '2026-11-25T09:00:00Z');
        $this->pull->editedOwnerComment('changes '.self::HEAD.' Drop the tests.', '2026-11-25T08:30:00Z', '2026-11-25T09:05:00Z');

        self::assertSame('changes 09:00:00 Keep the old default.', $this->newest());
    }

    public function testOfTwoSendBacksInOneSecondOnlyTheNeverEditedOneCounts(): void
    {
        $this->pull->editedOwnerComment('changes '.self::HEAD.' Drop the tests.', '2026-11-25T09:00:00Z', '2026-11-25T09:00:00Z');
        $this->pull->commented(self::OWNER, 'changes '.self::HEAD.' Keep the old default.', '2026-11-25T09:00:00Z');

        self::assertSame('changes 09:00:00 Keep the old default.', $this->newest());
    }

    public function testTheEditsAreReadAfterTheTextAndOnlyForASendBackOfThisHead(): void
    {
        $this->pull->commented(self::OWNER, 'Looks fine.', '2026-11-25T09:00:00Z');
        $this->newest();
        $this->pull->commented(self::OWNER, 'changes '.self::HEAD, '2026-11-25T09:10:00Z');
        $this->newest();

        self::assertSame(['comments', 'reviews', 'comments', 'reviews', 'edits'], $this->pull->read);
    }

    public function testASendBackWhoseEditsGitHubDoesNotShowFailsTheRead(): void
    {
        $this->pull->commented(self::OWNER, 'changes '.self::HEAD.' Stop.', '2026-11-25T09:00:00Z');
        $this->pull->statuses['edits'] = 403;

        $this->expectException(ForgeReadFailed::class);

        $this->newest();
    }

    public function testADecisionOnTheSecondPageOfTheCommentsAndOfTheReviewsIsRead(): void
    {
        for ($entry = 0; $entry < 100; ++$entry) {
            $this->pull->commented(RecordedTrust::WRITER, 'Looks fine.', '2026-11-25T08:30:00Z');
            $this->pull->reviewed('COMMENTED', '2026-11-25T08:30:00Z');
        }
        $this->pull->commented(self::OWNER, 'approve '.self::HEAD, '2026-11-25T09:00:00Z');
        $first = $this->newest();
        $this->pull->reviewed('CHANGES_REQUESTED', '2026-11-25T09:10:00Z');

        self::assertSame(['approval 09:00:00 ', 'changes 09:10:00 '], [$first, $this->newest()]);
    }

    public function testAnApproveCommentFromBeforeTheHeadWasPushedAgainApprovesNothing(): void
    {
        $this->pull->pushes = [$this->pull->push(self::HEAD, '2026-11-25T10:00:00Z'), $this->pull->push(self::OTHER, '2026-11-25T09:30:00Z'), $this->pull->push(self::HEAD, RecordedOwnerDecisions::PUSHED_AT)];
        $this->pull->commented(self::OWNER, 'approve '.self::HEAD, '2026-11-25T09:00:00Z');

        self::assertNull($this->newest());
    }

    public function testAnApproveCommentOnAForksHeadCountsByTheForksOwnPushes(): void
    {
        $this->pull->source['repo'] = ['full_name' => 'someone/widget.fork'];
        $this->pull->commented(self::OWNER, 'approve '.self::HEAD, '2026-11-25T09:00:00Z');

        self::assertSame('approval 09:00:00 ', $this->newest());
    }

    /**
     * @param Closure(RecordedOwnerDecisions): void $hidden
     */
    #[DataProvider('pushesGitHubDoesNotShow')]
    public function testAnApproveCommentWhosePushGitHubDoesNotShowApprovesNothing(Closure $hidden): void
    {
        $this->pull->commented(self::OWNER, 'approve '.self::HEAD, '2026-11-25T09:00:00Z');
        $hidden($this->pull);

        self::assertNull($this->newest());
    }

    /**
     * @return iterable<string, array{Closure(RecordedOwnerDecisions): void}>
     */
    public static function pushesGitHubDoesNotShow(): iterable
    {
        yield 'the branch moved on since the listing' => [static function (RecordedOwnerDecisions $pull): void { $pull->source['sha'] = self::OTHER; }];
        yield 'the fork was deleted' => [static function (RecordedOwnerDecisions $pull): void { $pull->source['repo'] = null; }];
        yield 'the fork is hidden from the App' => [static function (RecordedOwnerDecisions $pull): void { $pull->statuses['pushes'] = 404; }];
        yield 'the push is not listed yet' => [static function (RecordedOwnerDecisions $pull): void { $pull->pushes = []; }];
    }

    /**
     * @param Closure(RecordedOwnerDecisions): void $broken
     */
    #[DataProvider('unreadableAnswers')]
    public function testAnAnswerThatCannotBeReadFailsInsteadOfLettingAnApprovalStand(Closure $broken): void
    {
        $this->pull->commented(self::OWNER, 'approve '.self::HEAD, '2026-11-25T09:00:00Z');
        $broken($this->pull);

        $this->expectException(ForgeReadFailed::class);

        $this->newest();
    }

    /**
     * @return iterable<string, array{Closure(RecordedOwnerDecisions): void}>
     */
    public static function unreadableAnswers(): iterable
    {
        yield 'the comments are refused' => [static function (RecordedOwnerDecisions $pull): void { $pull->statuses['comments'] = 403; }];
        yield 'the reviews are refused' => [static function (RecordedOwnerDecisions $pull): void { $pull->statuses['reviews'] = 403; }];
        yield 'the pushes are refused' => [static function (RecordedOwnerDecisions $pull): void { $pull->statuses['pushes'] = 403; }];
        yield 'a review that is no object' => [static function (RecordedOwnerDecisions $pull): void { $pull->reviews[] = 'review'; }];
        yield 'a review without its author' => [static function (RecordedOwnerDecisions $pull): void { $pull->reviews[] = ['commit_id' => self::HEAD, 'state' => 'CHANGES_REQUESTED']; }];
        yield 'a review whose commit is no commit id' => [static fn (RecordedOwnerDecisions $pull) => $pull->reviewed('CHANGES_REQUESTED', '2026-11-25T09:10:00Z', ['commit_id' => 7])];
        yield 'a review whose author has no name' => [static fn (RecordedOwnerDecisions $pull) => $pull->reviewed('CHANGES_REQUESTED', '2026-11-25T09:10:00Z', ['user' => ['type' => 'User']])];
        yield 'a review of the owner in an unknown state' => [static fn (RecordedOwnerDecisions $pull) => $pull->reviewed('WITHDRAWN', '2026-11-25T09:10:00Z')];
        yield 'a review of the owner without its time' => [static fn (RecordedOwnerDecisions $pull) => $pull->reviewed('CHANGES_REQUESTED', '2026-11-25T09:10:00Z', ['submitted_at' => null])];
        yield 'an approving review without its id' => [static fn (RecordedOwnerDecisions $pull) => $pull->reviewed('APPROVED', '2026-11-25T09:10:00Z', ['id' => null])];
        yield 'a review of the owner whose text is no text' => [static fn (RecordedOwnerDecisions $pull) => $pull->reviewed('CHANGES_REQUESTED', '2026-11-25T09:10:00Z', ['body' => 7])];
        yield 'a pull request without its branch' => [static function (RecordedOwnerDecisions $pull): void { $pull->source = ['sha' => self::HEAD]; }];
        yield 'a head repository whose name leads elsewhere' => [static function (RecordedOwnerDecisions $pull): void { $pull->source['repo'] = ['full_name' => 'acme/..']; }];
        yield 'pushes that are no list' => [static function (RecordedOwnerDecisions $pull): void { $pull->pushes = ['after' => self::HEAD]; }];
        yield 'a push without its time' => [static function (RecordedOwnerDecisions $pull): void { $pull->pushes = [['after' => self::HEAD]]; }];
        yield 'a push at a time that is no moment' => [static function (RecordedOwnerDecisions $pull): void { $pull->pushes = [$pull->push(self::HEAD, 'yesterday')]; }];
    }

    public function testWordsOnHeadsTheBranchMovedPastAreReadTogetherEachForItsOwnHead(): void
    {
        $this->movedTo('4444444444444444444444444444444444444444');
        $this->pull->pushes[] = $this->pull->push(self::OTHER, '2026-11-25T07:00:00Z');
        $this->pull->commented(self::OWNER, 'approve '.self::HEAD, '2026-11-25T11:00:00Z');
        $this->pull->commented(self::OWNER, 'changes '.self::OTHER.' Stop.', '2026-11-25T11:10:00Z');

        self::assertSame([self::HEAD => 'approval 11:00:00 ', self::OTHER => 'changes 11:10:00 Stop.'], array_map($this->said(...), $this->onEarlier(self::HEAD, self::OTHER)));
        self::assertSame(['comments', 'reviews', 'pull', 'pushes', 'edits'], $this->pull->read);
    }

    /**
     * @param Closure(RecordedOwnerDecisions): void $given
     */
    #[DataProvider('approvalsOfAnEarlierHeadThatDoNotCount')]
    public function testAnApproveCommentOnAnEarlierHeadCountsOnlyAfterItsLastPushButIsStillShown(Closure $given): void
    {
        $this->movedTo(self::OTHER);
        $this->pull->commented(self::OWNER, 'approve '.self::HEAD, '2026-11-25T11:00:00Z');
        $given($this->pull);

        $newest = $this->onEarlier(self::HEAD)[self::HEAD];

        self::assertSame([null, ['11:00:00']], [$newest->decision, $this->shownIn($newest)]);
    }

    /**
     * @return iterable<string, array{Closure(RecordedOwnerDecisions): void}>
     */
    public static function approvalsOfAnEarlierHeadThatDoNotCount(): iterable
    {
        yield 'the branch was on the head again since' => [static function (RecordedOwnerDecisions $pull): void { $pull->pushes = [$pull->push(self::HEAD, '2026-11-25T11:00:00Z'), ...$pull->pushes]; }];
        yield 'the push is not on the page GitHub answers' => [static function (RecordedOwnerDecisions $pull): void { $pull->pushes = [$pull->push(self::OTHER, '2026-11-25T10:00:00Z')]; }];
        yield 'the fork was deleted' => [static function (RecordedOwnerDecisions $pull): void { $pull->source['repo'] = null; }];
        yield 'the fork is hidden from the App' => [static function (RecordedOwnerDecisions $pull): void { $pull->statuses['pushes'] = 404; }];
    }

    /**
     * @param Closure(RecordedOwnerDecisions): void $left
     * @param list<string>                          $shown
     */
    #[DataProvider('whatIsLeftOfAnApproval')]
    public function testAnEarlierHeadShowsEveryApprovalThatWasNotWithdrawn(Closure $left, array $shown): void
    {
        $this->movedTo(self::OTHER);
        $left($this->pull);

        self::assertSame($shown, $this->shownIn($this->onEarlier(self::HEAD)[self::HEAD]));
    }

    /**
     * @return iterable<string, array{Closure(RecordedOwnerDecisions): void, list<string>}>
     */
    public static function whatIsLeftOfAnApproval(): iterable
    {
        $at = '2026-11-25T09:00:00Z';
        yield 'nothing, because the comment was deleted' => [static function (): void {}, []];
        yield 'an approving review' => [static fn (RecordedOwnerDecisions $pull) => $pull->reviewed('APPROVED', $at), ['09:00:00']];
        yield 'an approving review whose commit is gone' => [static fn (RecordedOwnerDecisions $pull) => $pull->reviewed('APPROVED', $at, ['commit_id' => null]), ['unplaced review 1']];
        yield 'a dismissed review whose commit is gone' => [static fn (RecordedOwnerDecisions $pull) => $pull->reviewed('DISMISSED', $at, ['commit_id' => null]), []];
        yield 'another account\'s approving review whose commit is gone' => [static fn (RecordedOwnerDecisions $pull) => $pull->reviewed('APPROVED', $at, ['commit_id' => null, 'user' => ['login' => RecordedTrust::WRITER, 'type' => 'User']]), []];
        yield 'a dismissed review' => [static fn (RecordedOwnerDecisions $pull) => $pull->reviewed('DISMISSED', $at), []];
        yield 'a review requesting changes' => [static fn (RecordedOwnerDecisions $pull) => $pull->reviewed('CHANGES_REQUESTED', $at), []];
        yield 'an edited comment' => [static fn (RecordedOwnerDecisions $pull) => $pull->editedOwnerComment('approve '.self::HEAD, $at, '2026-11-25T09:00:05Z'), []];
        yield 'an approval of another head' => [static fn (RecordedOwnerDecisions $pull) => $pull->reviewed('APPROVED', $at, ['commit_id' => self::OTHER]), []];
    }

    // Because an answer that is not whole would show an approval as withdrawn that still stands.
    #[TestWith(['comments', 403])]
    #[TestWith(['reviews', 502])]
    #[TestWith(['pushes', 403])]
    public function testARefusedReadOfEarlierHeadsFailsInsteadOfShowingNoApproval(string $refused, int $status): void
    {
        $this->movedTo(self::OTHER);
        $this->pull->commented(self::OWNER, 'approve '.self::HEAD, '2026-11-25T11:00:00Z');
        $this->pull->statuses[$refused] = $status;

        $this->expectException(ForgeReadFailed::class);

        $this->onEarlier(self::HEAD);
    }

    public function testAnInstallThatNamesNoOwnerSaysNothingOfTheApprovalsOfEarlierHeads(): void
    {
        $newest = $this->pull->reader('')->newestDecisionsOnEarlier('alpha', new ChangeId(self::PULL), [new CommitId(self::HEAD)]);

        self::assertSame([[self::HEAD], null, []], [array_keys($newest), $newest[self::HEAD]->approvalsShown, $this->pull->read]);
    }

    public function testEarlierHeadsOfAPullRequestOutsideTheProjectsRepositoryAreRefusedBeforeAnyRead(): void
    {
        $this->expectException(ChangeNotFound::class);

        try {
            $this->pull->reader()->newestDecisionsOnEarlier('alpha', new ChangeId('https://github.com/acme/other/pull/8'), [new CommitId(self::HEAD)]);
        } finally {
            self::assertSame([], $this->pull->read);
        }
    }

    public function testAnInstallThatNamesNoOwnerReadsNothingAndDecidesNothing(): void
    {
        $this->pull->commented(self::OWNER, 'approve '.self::HEAD, '2026-11-25T09:00:00Z');

        self::assertSame([null, []], [$this->pull->reader('')->newestDecisionOn('alpha', new ChangeId(self::PULL), new CommitId(self::HEAD))->decision, $this->pull->read]);
    }

    public function testAPullRequestOutsideTheProjectsRepositoryIsRefusedBeforeAnyRead(): void
    {
        $this->expectException(ChangeNotFound::class);

        try {
            $this->pull->reader()->newestDecisionOn('alpha', new ChangeId('https://github.com/acme/other/pull/8'), new CommitId(self::HEAD));
        } finally {
            self::assertSame([], $this->pull->read);
        }
    }

    protected function setUp(): void
    {
        $this->pull = new RecordedOwnerDecisions('acme/widget', 8, self::HEAD);
    }

    // The kind, the time of day and the note in one line, so a test names all three at once.
    private function newest(): ?string
    {
        return $this->said($this->pull->reader()->newestDecisionOn('alpha', new ChangeId(self::PULL), new CommitId(self::HEAD)));
    }

    private function movedTo(string $head): void
    {
        $this->pull->source['sha'] = $head;
        $this->pull->pushes = [$this->pull->push($head, '2026-11-25T10:00:00Z'), $this->pull->push(self::HEAD, RecordedOwnerDecisions::PUSHED_AT)];
    }

    private function said(NewestOwnerDecision $newest): ?string
    {
        $decision = $newest->decision;

        return $decision instanceof OwnerHeadDecision ? $this->inOneLine($decision->kind, $decision->decidedAt, $decision->note) : null;
    }

    private function inOneLine(OwnerDecisionKind $kind, DateTimeImmutable $decidedAt, string $note): string
    {
        return sprintf('%s %s %s', $kind->value, $decidedAt->format('H:i:s'), $note);
    }

    /**
     * @return array<string, NewestOwnerDecision>
     */
    private function onEarlier(string $head, string ...$more): array
    {
        return $this->pull->reader()->newestDecisionsOnEarlier('alpha', new ChangeId(self::PULL), array_map(static fn (string $hash): CommitId => new CommitId($hash), [$head, ...array_values($more)]));
    }

    /**
     * @return list<string>
     */
    private function shownIn(NewestOwnerDecision $newest): array
    {
        return [
            ...array_map(static fn (DateTimeImmutable $shown): string => $shown->format('H:i:s'), $newest->approvalsShown ?? self::fail('The approvals were read.')),
            ...array_map(static fn (OwnerHeadDecision $unplaced): string => 'unplaced review '.$unplaced->review, $newest->unplacedApprovals),
        ];
    }
}
