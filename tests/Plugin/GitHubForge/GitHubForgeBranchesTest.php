<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubForge;

use Intakt\Core\Git\Contract\ArchivedHead;
use Intakt\Core\Git\Contract\ArchivedHeadPush;
use Intakt\Core\Git\Contract\BranchHead;
use Intakt\Core\Git\Contract\BranchNotPushed;
use Intakt\Core\Git\Contract\GitCall;
use Intakt\Core\Git\Contract\HardenedGit;
use Intakt\Core\Git\Contract\RemoteCredential;
use Intakt\Core\Git\Contract\RemoteWrite;
use Intakt\Core\Git\Domain\Mirrors;
use Intakt\Core\Git\UseCase\PushBranch\BranchGit;
use Intakt\Core\Git\UseCase\PushBranch\GuardedRun;
use Intakt\Core\Git\UseCase\PushBranch\PushArchivedHead;
use Intakt\Core\Git\UseCase\PushBranch\PushLockName;
use Intakt\Plugin\Forge\Contract\BranchChange;
use Intakt\Plugin\Forge\Contract\BranchChangeState;
use Intakt\Plugin\Forge\Contract\BranchRestore;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeBranch;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\GitHubForge\Domain\ExpectedInstallation;
use Intakt\Plugin\GitHubForge\Infrastructure\AppJwt;
use Intakt\Plugin\GitHubForge\Infrastructure\CheckedInstallationTokens;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubBranchCalls;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubCalls;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubForgeBranches;
use Intakt\Plugin\GitHubForge\Infrastructure\InstallationReadBack;
use Intakt\Plugin\GitHubForge\Infrastructure\InstallationReader;
use Intakt\Plugin\GitHubForge\Infrastructure\InstallationTokenMinter;
use Intakt\Plugin\GitHubForge\Infrastructure\InstallationTokens;
use Intakt\Plugin\GitHubForge\Infrastructure\NextLinks;
use Intakt\Plugin\GitHubForge\Infrastructure\RepositoryAddress;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpClient\Retry\GenericRetryStrategy;
use Symfony\Component\HttpClient\RetryableHttpClient;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Process\Process;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Throwable;

// Recorded GitHub answers keyed by method and URL (a body, or three digits for an HTTP status), with every request kept, because a test must see which pages were read and that no delete was sent.
#[CoversClass(GitHubForgeBranches::class)]
#[CoversClass(GitHubBranchCalls::class)]
#[CoversClass(RepositoryAddress::class)]
#[UsesClass(ArchivedHead::class)]
#[UsesClass(BranchHead::class)]
#[UsesClass(BranchNotPushed::class)]
#[UsesClass(BranchRestore::class)]
#[UsesClass(BranchGit::class)]
#[UsesClass(GitCall::class)]
#[UsesClass(GuardedRun::class)]
#[UsesClass(HardenedGit::class)]
#[UsesClass(Mirrors::class)]
#[UsesClass(PushArchivedHead::class)]
#[UsesClass(PushLockName::class)]
#[UsesClass(RemoteCredential::class)]
#[UsesClass(GitHubCalls::class)]
#[UsesClass(CheckedInstallationTokens::class)]
#[UsesClass(ForgeBranch::class)]
#[UsesClass(BranchChange::class)]
#[UsesClass(CommitId::class)]
#[UsesClass(NextLinks::class)]
#[UsesClass(AppJwt::class)]
#[UsesClass(InstallationTokens::class)]
#[UsesClass(InstallationTokenMinter::class)]
#[UsesClass(InstallationReadBack::class)]
#[UsesClass(InstallationReader::class)]
#[UsesClass(ExpectedInstallation::class)]
final class GitHubForgeBranchesTest extends TestCase
{
    private const string HEAD = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const string OLDER = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
    private const string BASE = 'cccccccccccccccccccccccccccccccccccccccc';
    private const string REPOSITORY = 'https://api.github.com/repos/acme/widgets';
    private const string DELETION = 'POST https://api.github.com/graphql';
    private const string INTAKT = 'intakt@example.com';

    private ?GitHubBranchOnDisk $remote = null;
    /** @var array<string, string> */
    private array $answers = [];
    /** @var array<string, string> */
    private array $links = [];
    /** @var list<string> */
    private array $requests = [];

    public function testBranchesAreListedWithTheirHeadAndWhetherTheyAreTheDefaultOrProtected(): void
    {
        $this->defaultBranchIs('main');
        $this->answers['GET '.$this->branchPage(1)] = sprintf('[{"name":"main","commit":{"sha":"%1$s"},"protected":true},{"name":"intakt/7-old","commit":{"sha":"%2$s"},"protected":false},{"name":"guarded","commit":{"sha":"%2$s"},"protected":true}]', self::BASE, self::HEAD);

        self::assertEquals(
            [new ForgeBranch('main', new CommitId(self::BASE), true, true, false), new ForgeBranch('intakt/7-old', new CommitId(self::HEAD), false, false, false), new ForgeBranch('guarded', new CommitId(self::HEAD), false, true, false)],
            $this->forge()->branches(),
        );
    }

    public function testABranchNamedAsAReleaseIsListedAsNotDeletable(): void
    {
        $this->defaultBranchIs('main');
        $this->answers['GET '.$this->branchPage(1)] = sprintf('[{"name":"release/1.x","commit":{"sha":"%s"},"protected":false}]', self::HEAD);

        $branch = $this->forge()->branches()[0];

        self::assertTrue($branch->isRelease());
        self::assertFalse($branch->isDeletable());
    }

    public function testABranchOnTheNextPageOfTheListingIsListed(): void
    {
        $this->defaultBranchIs('main');
        $this->answers['GET '.$this->branchPage(1)] = sprintf('[{"name":"main","commit":{"sha":"%s"},"protected":true}]', self::BASE);
        $this->links['GET '.$this->branchPage(1)] = '<'.self::REPOSITORY.'/branches?per_page=100&page=2>; rel="next"';
        $this->answers['GET '.$this->branchPage(2)] = sprintf('[{"name":"intakt/7-old","commit":{"sha":"%s"},"protected":false}]', self::HEAD);

        self::assertSame(['main', 'intakt/7-old'], array_map(static fn (ForgeBranch $branch): string => $branch->name, $this->forge()->branches()));
    }

    public function testABranchListedWithoutItsProtectedFlagFailsTheRead(): void
    {
        $this->defaultBranchIs('main');
        $this->answers['GET '.$this->branchPage(1)] = sprintf('[{"name":"intakt/7-old","commit":{"sha":"%s"}}]', self::HEAD);

        $this->expectExceptionObject(new ForgeReadFailed('GitHub answered a branch without "protected".'));

        $this->forge()->branches();
    }

    public function testAnEmptyObjectInPlaceOfTheBranchListingFailsTheRead(): void
    {
        $this->defaultBranchIs('main');
        $this->answers['GET '.$this->branchPage(1)] = '{}';

        $this->expectException(ForgeReadFailed::class);

        $this->forge()->branches();
    }

    public function testAListingThatNamesANextPageOnEveryPageFailsAtTheCap(): void
    {
        $this->defaultBranchIs('main');
        foreach (range(1, 100) as $page) {
            $this->answers['GET '.$this->branchPage($page)] = '[]';
            $this->links['GET '.$this->branchPage($page)] = '<'.self::REPOSITORY.'/branches?page='.($page + 1).'>; rel="next"';
        }

        $this->expectExceptionObject(new ForgeReadFailed('GitHub lists more than 100 pages, more than this forge reads.'));

        $this->forge()->branches();
    }

    public function testAnUnreadableLinkHeaderFailsTheRead(): void
    {
        $this->defaultBranchIs('main');
        $this->answers['GET '.$this->branchPage(1)] = '[]';
        $this->links['GET '.$this->branchPage(1)] = 'page=2; rel=next';

        $this->expectException(ForgeReadFailed::class);

        $this->forge()->branches();
    }

    public function testTheMergedPullRequestOfTheBranchsHeadIsItsChange(): void
    {
        $this->answers['GET '.$this->pulls(1)] = $this->pull('merged', self::HEAD);

        self::assertEquals(new BranchChange(BranchChangeState::Merged), $this->forge()->changeOf($this->branch()));
        self::assertSame(['GET '.$this->pulls(1)], $this->requests);
    }

    public function testAClosedUnmergedPullRequestCarriesItsLabels(): void
    {
        $this->answers['GET '.$this->pulls(1)] = $this->pull('closed', self::HEAD, 'keep');

        self::assertEquals(new BranchChange(BranchChangeState::ClosedUnmerged, 'keep'), $this->forge()->changeOf($this->branch()));
    }

    public function testAnOpenPullRequestOnTheSecondPageWinsOverANewerClosedOne(): void
    {
        $this->answers['GET '.$this->pulls(1)] = $this->pull('closed', self::HEAD);
        $this->links['GET '.$this->pulls(1)] = '<'.self::REPOSITORY.'/pulls?page=2>; rel="next"';
        $this->answers['GET '.$this->pulls(2)] = $this->pull('open', self::HEAD);

        self::assertSame(BranchChangeState::Open, $this->forge()->changeOf($this->branch())?->state);
    }

    public function testAKeepLabelOnAPullRequestOnTheSecondPageIsCarried(): void
    {
        $this->answers['GET '.$this->pulls(1)] = $this->pull('merged', self::HEAD);
        $this->links['GET '.$this->pulls(1)] = '<'.self::REPOSITORY.'/pulls?page=2>; rel="next"';
        $this->answers['GET '.$this->pulls(2)] = $this->pull('closed', self::OLDER, 'keep');

        self::assertEquals(new BranchChange(BranchChangeState::Merged, 'keep'), $this->forge()->changeOf($this->branch()));
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function pullRequestsOfAnOlderHead(): iterable
    {
        yield 'merged' => ['merged', []];
        yield 'closed unmerged' => ['closed', []];
        yield 'merged with another label' => ['merged', ['bug']];
    }

    /**
     * @param list<string> $labels
     */
    #[DataProvider('pullRequestsOfAnOlderHead')]
    public function testABranchThatMovedPastItsLastPullRequestHasNoneSoAPersonsNewCommitCanClaimIt(string $state, array $labels): void
    {
        $this->answers['GET '.$this->pulls(1)] = $this->pull($state, self::OLDER, ...$labels);

        self::assertNull($this->forge()->changeOf($this->branch()));
    }

    public function testAKeepLabelOnAClosedPullRequestOfAnOlderHeadOnTheSecondPageIsCarried(): void
    {
        $this->answers['GET '.$this->pulls(1)] = '[]';
        $this->links['GET '.$this->pulls(1)] = '<'.self::REPOSITORY.'/pulls?page=2>; rel="next"';
        $this->answers['GET '.$this->pulls(2)] = $this->pull('closed', self::OLDER, 'keep');

        self::assertEquals(new BranchChange(BranchChangeState::ClosedUnmerged, 'keep'), $this->forge()->changeOf($this->branch()));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function mergeMomentsThatAreNone(): iterable
    {
        yield 'empty' => ['""'];
        yield 'not a moment' => ['"yesterday"'];
        yield 'an impossible date' => ['"2026-13-40T10:00:00Z"'];
        yield 'a day the month lacks' => ['"2026-02-30T10:00:00Z"'];
        yield 'a moment followed by a NUL byte' => ['"2026-11-24T10:00:00Z\u0000"'];
        yield 'a number' => ['1'];
    }

    #[DataProvider('mergeMomentsThatAreNone')]
    public function testAClosedPullRequestWhoseMergeMomentIsNoMomentFailsInsteadOfMeaningMerged(string $mergedAt): void
    {
        $this->answers['GET '.$this->pulls(1)] = sprintf('[{"state":"closed","merged_at":%s,"labels":[],"head":{"sha":"%s"}}]', $mergedAt, self::HEAD);

        $this->expectExceptionObject(new ForgeReadFailed('GitHub listed a closed pull request whose "merged_at" is neither null nor a moment.'));

        $this->forge()->changeOf($this->branch());
    }

    public function testABranchWithoutAPullRequestOnAnyPageHasNone(): void
    {
        $this->answers['GET '.$this->pulls(1)] = '[]';
        $this->links['GET '.$this->pulls(1)] = '<'.self::REPOSITORY.'/pulls?page=2>; rel="next"';
        $this->answers['GET '.$this->pulls(2)] = '[]';

        self::assertNull($this->forge()->changeOf($this->branch()));
        self::assertCount(2, $this->requests);
    }

    public function testAPullRequestLookupGitHubCannotAnswerFailsInsteadOfMeaningNone(): void
    {
        $this->answers['GET '.$this->pulls(1)] = '500';

        $this->expectExceptionObject(new ForgeReadFailed('GitHub answered 500 to a read.'));

        $this->forge()->changeOf($this->branch());
    }

    public function testAPullRequestLookupWhoseSecondPageFailsFailsInsteadOfMeaningNone(): void
    {
        $this->answers['GET '.$this->pulls(1)] = '[]';
        $this->links['GET '.$this->pulls(1)] = '<'.self::REPOSITORY.'/pulls?page=2>; rel="next"';
        $this->answers['GET '.$this->pulls(2)] = 'not json';

        try {
            $this->forge()->changeOf($this->branch());
            self::fail('A failed second page read as no pull request.');
        } catch (ForgeReadFailed $failed) {
            self::assertSame('GitHub answered something other than JSON.', $failed->getMessage());
        }
    }

    public function testAPullRequestWithoutItsLabelsFailsTheRead(): void
    {
        $this->answers['GET '.$this->pulls(1)] = sprintf('[{"state":"open","merged_at":null,"head":{"sha":"%s"}}]', self::HEAD);

        $this->expectExceptionObject(new ForgeReadFailed('GitHub listed a pull request without the list "labels".'));

        $this->forge()->changeOf($this->branch());
    }

    public function testAnObjectWithNumberedKeysInPlaceOfTheLabelsFailsTheRead(): void
    {
        $this->answers['GET '.$this->pulls(1)] = sprintf('[{"state":"open","merged_at":null,"labels":{"0":{"name":"keep"}},"head":{"sha":"%s"}}]', self::HEAD);

        $this->expectExceptionObject(new ForgeReadFailed('GitHub listed a pull request without the list "labels".'));

        $this->forge()->changeOf($this->branch());
    }

    public function testAClosedPullRequestWithoutItsMergeMomentFailsTheRead(): void
    {
        $this->answers['GET '.$this->pulls(1)] = sprintf('[{"state":"closed","labels":[],"head":{"sha":"%s"}}]', self::HEAD);

        $this->expectExceptionObject(new ForgeReadFailed('GitHub listed a pull request without "merged_at".'));

        $this->forge()->changeOf($this->branch());
    }

    public function testAPullRequestWithAMalformedHeadFailsTheRead(): void
    {
        $this->answers['GET '.$this->pulls(1)] = $this->pull('closed', 'not-a-commit');

        $this->expectExceptionObject(new ForgeReadFailed('GitHub answered a commit that is not a commit id.'));

        $this->forge()->changeOf($this->branch());
    }

    public function testAnEmptyObjectInPlaceOfThePullRequestListingFailsTheRead(): void
    {
        $this->answers['GET '.$this->pulls(1)] = '{}';

        $this->expectException(ForgeReadFailed::class);

        $this->forge()->changeOf($this->branch());
    }

    public function testACommitByAnotherAuthorIsAPersons(): void
    {
        $this->defaultBranchAt(self::BASE);
        $this->answers['GET '.$this->compare(1)] = $this->comparison(1, $this->commit('alice@example.com', self::INTAKT));

        self::assertTrue($this->forge()->hasCommitByAPerson($this->branch(), self::INTAKT));
    }

    public function testACommitByAnotherCommitterIsAPersons(): void
    {
        $this->defaultBranchAt(self::BASE);
        $this->answers['GET '.$this->compare(1)] = $this->comparison(1, $this->commit(self::INTAKT, 'alice@example.com'));

        self::assertTrue($this->forge()->hasCommitByAPerson($this->branch(), self::INTAKT));
    }

    public function testABranchOfOnlyIntaktsCommitsHasNoneByAPersonWhateverTheLetterCase(): void
    {
        $this->defaultBranchAt(self::BASE);
        $this->answers['GET '.$this->compare(1)] = $this->comparison(2, $this->commit(self::INTAKT, self::INTAKT), $this->commit('Intakt@Example.com', self::INTAKT, self::OLDER));

        self::assertFalse($this->forge()->hasCommitByAPerson($this->branch(), self::INTAKT));
    }

    public function testACommitByAPersonOnTheSecondPageOfTheComparisonWithTheDefaultBranchsHeadIsFound(): void
    {
        $this->defaultBranchAt(self::BASE);
        $this->answers['GET '.$this->compare(1)] = $this->comparison(2, $this->commit(self::INTAKT, self::INTAKT));
        $this->links['GET '.$this->compare(1)] = '<'.self::REPOSITORY.'/compare?page=2>; rel="next"';
        $this->answers['GET '.$this->compare(2)] = $this->comparison(2, $this->commit('alice@example.com', self::INTAKT, self::OLDER));

        self::assertTrue($this->forge()->hasCommitByAPerson($this->branch(), self::INTAKT));
    }

    public function testAComparisonWhoseCommitsFallShortOfItsTotalFailsInsteadOfMeaningNoPerson(): void
    {
        $this->defaultBranchAt(self::BASE);
        $this->answers['GET '.$this->compare(1)] = $this->comparison(300, $this->commit(self::INTAKT, self::INTAKT));

        $this->expectExceptionObject(new ForgeReadFailed('GitHub answered a comparison whose commits do not add up to its total.'));

        $this->forge()->hasCommitByAPerson($this->branch(), self::INTAKT);
    }

    public function testAComparisonThatRepeatsACommitToMakeUpItsTotalFailsInsteadOfMeaningNoPerson(): void
    {
        $this->defaultBranchAt(self::BASE);
        $this->answers['GET '.$this->compare(1)] = $this->comparison(2, $this->commit(self::INTAKT, self::INTAKT));
        $this->links['GET '.$this->compare(1)] = '<'.self::REPOSITORY.'/compare?page=2>; rel="next"';
        $this->answers['GET '.$this->compare(2)] = $this->comparison(2, $this->commit(self::INTAKT, self::INTAKT));

        $this->expectExceptionObject(new ForgeReadFailed('GitHub answered a comparison that lists a commit more than once.'));

        $this->forge()->hasCommitByAPerson($this->branch(), self::INTAKT);
    }

    public function testACommitWithoutItsIdFailsTheRead(): void
    {
        $this->defaultBranchAt(self::BASE);
        $this->answers['GET '.$this->compare(1)] = sprintf('{"total_commits":1,"commits":[{"commit":{"author":{"email":"%1$s"},"committer":{"email":"%1$s"}}}]}', self::INTAKT);

        $this->expectExceptionObject(new ForgeReadFailed('GitHub answered without "sha".'));

        $this->forge()->hasCommitByAPerson($this->branch(), self::INTAKT);
    }

    public function testACommitWithoutAnAuthorEmailFailsTheRead(): void
    {
        $this->defaultBranchAt(self::BASE);
        $this->answers['GET '.$this->compare(1)] = $this->comparison(1, $this->commit('', self::INTAKT));

        $this->expectExceptionObject(new ForgeReadFailed('GitHub answered without "commit.author.email".'));

        $this->forge()->hasCommitByAPerson($this->branch(), self::INTAKT);
    }

    public function testAComparisonGitHubCannotAnswerFailsInsteadOfMeaningNoPerson(): void
    {
        $this->defaultBranchAt(self::BASE);
        $this->answers['GET '.$this->compare(1)] = '404';

        $this->expectExceptionObject(new ForgeReadFailed('GitHub answered 404 to a read.'));

        $this->forge()->hasCommitByAPerson($this->branch(), self::INTAKT);
    }

    public function testAnEmptyIdentityFailsTheRead(): void
    {
        $this->expectException(ForgeReadFailed::class);

        $this->forge()->hasCommitByAPerson($this->branch(), ' ');
    }

    public function testABranchStillAtTheListedHeadIsDeletedOnConditionOfThatHeadRightAfterItIsRead(): void
    {
        $this->remote = new GitHubBranchOnDisk();

        try {
            $this->forge()->delete($this->branchAt($this->remote->archived));

            self::assertSame('', $this->remote->head());
            self::assertSame([['name' => 'refs/heads/intakt/7-old', 'beforeOid' => $this->remote->archived, 'afterOid' => str_repeat('0', 40)]], $this->remote->refUpdates);
            self::assertSame(['GET '.self::REPOSITORY, 'GET '.self::REPOSITORY.'/branches/intakt/7-old', self::DELETION], $this->requests);
        } finally {
            $this->remote->remove();
        }
    }

    public function testAPushBetweenTheFinalReadAndTheDeletionLeavesTheBranchAtTheNewCommit(): void
    {
        $this->remote = new GitHubBranchOnDisk();
        $this->remote->pushRightAfterTheFinalRead();
        $refusal = null;

        try {
            $this->forge()->delete($this->branchAt($this->remote->archived));
        } catch (ForgeWriteFailed $refused) {
            $refusal = $refused->getMessage();
        } finally {
            $survived = $this->remote->head();
            $this->remote->remove();
        }

        self::assertSame($this->remote->pushed, $survived, 'The branch must still hold the commit pushed after the final read.');
        self::assertSame(sprintf('GitHub answered the deletion of the branch "intakt/7-old" at %s with errors: it may have moved since it was read, or may not be deleted.', $this->remote->archived), $refusal);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function answersThatConfirmNoDeletion(): iterable
    {
        $errors = sprintf('GitHub answered the deletion of the branch "intakt/7-old" at %s with errors: it may have moved since it was read, or may not be deleted.', self::HEAD);
        $unconfirmed = 'GitHub did not confirm the deletion of the branch "intakt/7-old": ';

        yield 'errors without data' => ['{"errors":[{"message":"Resource not accessible by integration"}]}', $errors];
        yield 'errors beside a confirmation' => [sprintf('{"data":{"updateRefs":{"clientMutationId":"%s"}},"errors":[]}', self::HEAD), $errors];
        yield 'no payload' => ['{"data":{"updateRefs":null}}', $unconfirmed.'GitHub answered without "data.updateRefs.clientMutationId".'];
        yield 'another mutation' => [sprintf('{"data":{"updateRefs":{"clientMutationId":"%s"}}}', self::OLDER), $unconfirmed.'GitHub answered another mutation.'];
        yield 'an empty object' => ['{}', $unconfirmed.'GitHub answered something other than an object with fields where one was expected.'];
        yield 'no JSON' => ['not json', $unconfirmed.'GitHub answered something other than JSON.'];
    }

    #[DataProvider('answersThatConfirmNoDeletion')]
    public function testADeletionGitHubDoesNotConfirmFailsAndIsNotSentAnotherWay(string $answer, string $reason): void
    {
        $this->defaultBranchIs('main');
        $this->answers['GET '.self::REPOSITORY.'/branches/intakt/7-old'] = $this->current('intakt/7-old', self::HEAD, 'false');
        $this->answers[self::DELETION] = $answer;

        try {
            $this->forge()->delete($this->branch());
            self::fail('A deletion GitHub did not confirm passed.');
        } catch (ForgeWriteFailed $failed) {
            self::assertSame($reason, $failed->getMessage());
            self::assertSame(['GET '.self::REPOSITORY, 'GET '.self::REPOSITORY.'/branches/intakt/7-old', self::DELETION], $this->requests);
        }
    }

    public function testABranchOfARepositoryAnsweredWithoutItsIdIsNotDeleted(): void
    {
        $this->answers['GET '.self::REPOSITORY] = '{"default_branch":"main"}';
        $this->answers['GET '.self::REPOSITORY.'/branches/intakt/7-old'] = $this->current('intakt/7-old', self::HEAD, 'false');

        try {
            $this->forge()->delete($this->branch());
            self::fail('A branch was deleted in a repository without an id.');
        } catch (ForgeWriteFailed $failed) {
            self::assertSame('The branch "intakt/7-old" was not deleted: GitHub answered without "node_id".', $failed->getMessage());
            self::assertNotContains(self::DELETION, $this->requests);
        }
    }

    public function testABranchWhoseHeadMovedBeforeTheFinalReadIsNotDeleted(): void
    {
        $this->defaultBranchIs('main');
        $this->answers['GET '.self::REPOSITORY.'/branches/intakt/7-old'] = $this->current('intakt/7-old', self::OLDER, 'false');

        $this->expectExceptionObject(new ForgeWriteFailed(sprintf('The branch "intakt/7-old" was not deleted: it moved to %s since it was listed at %s', self::OLDER, self::HEAD)));

        try {
            $this->forge()->delete($this->branch());
        } finally {
            self::assertNotContains(self::DELETION, $this->requests);
        }
    }

    /**
     * @return iterable<string, array{ForgeBranch}>
     */
    public static function branchesNeverDeleted(): iterable
    {
        yield 'default' => [new ForgeBranch('main', new CommitId(self::HEAD), true, false, false)];
        yield 'protected' => [new ForgeBranch('intakt/7-old', new CommitId(self::HEAD), false, true, false)];
        yield 'release' => [new ForgeBranch('release/1.x', new CommitId(self::HEAD), false, false, false)];
    }

    #[DataProvider('branchesNeverDeleted')]
    public function testADefaultProtectedOrReleaseBranchIsRefusedWithoutACall(ForgeBranch $branch): void
    {
        try {
            $this->forge()->delete($branch);
            self::fail('A branch that is never deleted was deleted.');
        } catch (ForgeWriteFailed) {
            self::assertSame([], $this->requests);
        }
    }

    public function testABranchThatBecameTheDefaultIsNotDeleted(): void
    {
        $this->defaultBranchIs('intakt/7-old');

        $this->expectExceptionObject(new ForgeWriteFailed('The branch "intakt/7-old" was not deleted: it is the default branch now'));

        $this->forge()->delete($this->branch());
    }

    public function testABranchThatBecameProtectedIsNotDeleted(): void
    {
        $this->defaultBranchIs('main');
        $this->answers['GET '.self::REPOSITORY.'/branches/intakt/7-old'] = $this->current('intakt/7-old', self::HEAD, 'true');

        $this->expectExceptionObject(new ForgeWriteFailed('The branch "intakt/7-old" was not deleted: it is protected now'));

        $this->forge()->delete($this->branch());
    }

    public function testABranchGitHubAnswersUnderAnotherNameIsNotDeleted(): void
    {
        $this->defaultBranchIs('main');
        $this->answers['GET '.self::REPOSITORY.'/branches/intakt/7-old'] = $this->current('intakt/7-renamed', self::HEAD, 'false');

        $this->expectExceptionObject(new ForgeWriteFailed('The branch "intakt/7-old" was not deleted: GitHub answered another branch'));

        $this->forge()->delete($this->branch());
    }

    public function testABranchWhoseHeadCannotBeReadIsNotDeleted(): void
    {
        $this->defaultBranchIs('main');

        $this->expectExceptionObject(new ForgeWriteFailed('The branch "intakt/7-old" was not deleted: GitHub answered 404 to a read.'));

        $this->forge()->delete($this->branch());
    }

    public function testABranchNameWithADotLedPartIsNotDeleted(): void
    {
        $this->defaultBranchIs('main');

        $this->expectExceptionObject(new ForgeWriteFailed('The branch "intakt/../hooks" was not deleted: The branch name "intakt/../hooks" is not one git gives a branch.'));

        $this->forge()->delete(new ForgeBranch('intakt/../hooks', new CommitId(self::HEAD), false, false, false));
    }

    public function testADeletionGitHubRefusesFails(): void
    {
        $this->defaultBranchIs('main');
        $this->answers['GET '.self::REPOSITORY.'/branches/intakt/7-old'] = $this->current('intakt/7-old', self::HEAD, 'false');
        $this->answers[self::DELETION] = '422';

        $this->expectExceptionObject(new ForgeWriteFailed('GitHub answered 422 to a branch deletion.'));

        $this->forge()->delete($this->branch());
    }

    public function testADeletionThatCannotReachGitHubFailsWithoutCarryingTheClientsException(): void
    {
        $this->defaultBranchIs('main');
        $this->answers['GET '.self::REPOSITORY.'/branches/intakt/7-old'] = $this->current('intakt/7-old', self::HEAD, 'false');
        $this->answers[self::DELETION] = 'unreachable';

        try {
            $this->forge()->delete($this->branch());
            self::fail('A deletion that never reached GitHub passed.');
        } catch (ForgeWriteFailed $failed) {
            self::assertStringStartsWith('GitHub could not be reached (', $failed->getMessage());
            self::assertNull($failed->getPrevious());
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function deletionsThatFailedOnTheWay(): iterable
    {
        yield 'dropped connection' => ['unreachable'];
        yield 'server error' => ['500'];
        yield 'busy' => ['503'];
    }

    #[DataProvider('deletionsThatFailedOnTheWay')]
    public function testADeletionThatFailedOnTheWayIsNotSentAgainWithoutReadingTheHead(string $answer): void
    {
        $this->defaultBranchIs('main');
        $this->answers['GET '.self::REPOSITORY.'/branches/intakt/7-old'] = $this->current('intakt/7-old', self::HEAD, 'false');
        $this->answers[self::DELETION] = $answer;

        try {
            $this->forge()->delete($this->branch());
            self::fail('A deletion that failed on the way passed.');
        } catch (ForgeWriteFailed) {
            self::assertSame(['GET '.self::REPOSITORY, 'GET '.self::REPOSITORY.'/branches/intakt/7-old', self::DELETION], $this->requests);
        }
    }

    public function testARateLimitedReadBeforeTheDeletionFailsAsRateLimitedAndDeletesNothing(): void
    {
        $this->defaultBranchIs('main');
        $this->answers['GET '.self::REPOSITORY.'/branches/intakt/7-old'] = 'limited';

        try {
            $this->forge()->delete($this->branch());
            self::fail('A deletion whose final read was rate limited passed.');
        } catch (ForgeRateLimited) {
            self::assertNotContains(self::DELETION, $this->requests);
        }
    }

    public function testARateLimitedDeletionFailsAsRateLimited(): void
    {
        $this->defaultBranchIs('main');
        $this->answers['GET '.self::REPOSITORY.'/branches/intakt/7-old'] = $this->current('intakt/7-old', self::HEAD, 'false');
        $this->answers[self::DELETION] = 'limited';

        $this->expectException(ForgeRateLimited::class);

        $this->forge()->delete($this->branch());
    }

    public function testAMissingBranchIsRestoredByARealGitPushIntoARepositoryWithoutItsCommitAndNoRefWriteThroughTheApi(): void
    {
        $root = sys_get_temp_dir().'/intakt-github-restore-'.bin2hex(random_bytes(6));
        $git = static fn (string ...$arguments): string => trim(new Process(['git', ...$arguments], null, ['GIT_DIR' => false, 'GIT_WORK_TREE' => false])->mustRun()->getOutput());
        $git('init', '--quiet', '--bare', $root.'/archive/alpha.git');
        $git('init', '--quiet', '--bare', $root.'/github.git');
        $head = $git('-C', $root.'/archive/alpha.git', '-c', 'user.name=Archive', '-c', 'user.email=archive@example.com', 'commit-tree', $git('-C', $root.'/archive/alpha.git', 'mktree'), '-m', 'archived');
        $push = new PushArchivedHead(new BranchGit(new HardenedGit(), new GuardedRun()), new LockFactory(new InMemoryStore()), new Mirrors($root.'/archive'));

        try {
            self::assertSame(1, new Process(['git', '-C', $root.'/github.git', 'cat-file', '-e', $head])->run());
            $this->forge(new GitHubAddressOnDisk($push, 'https://github.com/acme/widgets.git', 'installation-secret', $root.'/github.git'))->restore(new BranchRestore('alpha', 'intakt/7-old', new CommitId($head)));

            self::assertSame($head, $git('-C', $root.'/github.git', 'rev-parse', 'refs/heads/intakt/7-old'));
            self::assertSame(['GET '.self::REPOSITORY.'/branches/intakt/7-old'], $this->requests);
        } finally {
            new Filesystem()->remove($root);
        }
    }

    public function testABranchThatExistsIsNotRestoredAndNothingIsPushed(): void
    {
        $this->answers['GET '.self::REPOSITORY.'/branches/intakt/7-old'] = $this->current('intakt/7-old', self::OLDER, 'false');
        $push = $this->createMock(ArchivedHeadPush::class);
        $push->expects($this->never())->method('push');

        $this->expectExceptionObject(new ForgeWriteFailed('The branch "intakt/7-old" was not restored: it exists, and a restore never overwrites a branch.'));

        $this->forge($push)->restore($this->restore());
    }

    public function testABranchGitHubCannotSayExistsIsNotRestoredAndNothingIsPushed(): void
    {
        $this->answers['GET '.self::REPOSITORY.'/branches/intakt/7-old'] = '403';
        $push = $this->createMock(ArchivedHeadPush::class);
        $push->expects($this->never())->method('push');

        $this->expectExceptionObject(new ForgeWriteFailed('The branch "intakt/7-old" was not restored: GitHub answered 403 to a read.'));

        $this->forge($push)->restore($this->restore());
    }

    public function testARateLimitedReadBeforeTheRestoreFailsAsRateLimitedAndPushesNothing(): void
    {
        $this->answers['GET '.self::REPOSITORY.'/branches/intakt/7-old'] = 'limited';
        $push = $this->createMock(ArchivedHeadPush::class);
        $push->expects($this->never())->method('push');

        $this->expectException(ForgeRateLimited::class);

        $this->forge($push)->restore($this->restore());
    }

    public function testNoInstallationTokenIsInTheTraceOfARateLimitedReadBeforeTheRestore(): void
    {
        $this->answers['GET '.self::REPOSITORY.'/branches/intakt/7-old'] = 'limited';
        $ignored = ini_set('zend.exception_ignore_args', '0');

        try {
            $this->forge()->restore($this->restore());
            self::fail('A rate-limited read must not count as a restore.');
        } catch (ForgeRateLimited $limited) {
            self::assertStringNotContainsString('installation-secret', print_r($limited->getTrace(), true));
        } finally {
            ini_set('zend.exception_ignore_args', (string) $ignored);
        }
    }

    /**
     * @return iterable<string, array{list<array{string, int}>}>
     */
    public static function callsThatFailBeforeTheRestore(): iterable
    {
        $minted = ['{"token":"token-marker","expires_at":"2026-11-25T11:00:00Z"}', 201];
        $granted = ['{"permissions":{"contents":"write","pull_requests":"write","workflows":"write"}}', 200];
        $listed = ['{"total_count":2,"repositories":[{"full_name":"acme/widget"},{"full_name":"acme/gadget"}]}', 200];

        yield 'the exchange is refused' => [[['', 401]]];
        yield 'the exchange is unreachable' => [[['', 0]]];
        yield 'the exchange answers no expiry' => [[['{"token":"token-marker"}', 201]]];
        yield 'the minted token lapses too soon' => [[['{"token":"token-marker","expires_at":"2026-11-25T10:00:10Z"}', 201]]];
        foreach (['the permissions read' => [$minted], 'the repositories read' => [$minted, $granted], 'the branch read' => [$minted, $granted, $listed]] as $call => $before) {
            yield $call.' is rate-limited' => [[...$before, ['', 429]]];
            yield $call.' is refused' => [[...$before, ['', 401]]];
            yield $call.' is unreachable' => [[...$before, ['', 0]]];
        }
        yield 'the permissions are not JSON' => [[$minted, ['no JSON', 200]]];
        yield 'the permissions are invalid' => [[$minted, ['{"permissions":{"contents":1}}', 200]]];
        yield 'the repositories are not JSON' => [[$minted, $granted, ['no JSON', 200]]];
        yield 'a repository has no name' => [[$minted, $granted, ['{"total_count":1,"repositories":[{}]}', 200]]];
        yield 'the listing is short' => [[$minted, $granted, ['{"total_count":2,"repositories":[]}', 200]]];
        yield 'the installation differs' => [[$minted, ['{"permissions":{"contents":"read"}}', 200], $listed]];
    }

    /**
     * @param list<array{string, int}> $answers
     */
    #[DataProvider('callsThatFailBeforeTheRestore')]
    public function testNoCredentialIsInATraceOfACallThatFailsBeforeTheRestore(array $answers): void
    {
        $clock = new MockClock('2026-11-25 10:00:00 UTC');
        $proofs = [];
        // Made here, because the data provider's values are in the frames of the test runner.
        $token = 'token-'.bin2hex(random_bytes(8));
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use (&$answers, &$proofs, $token): MockResponse {
            $proofs[] = preg_replace('/^.* /', '', self::authorizationIn($options));
            [$body, $status] = array_shift($answers) ?? self::fail('A call was sent after the one that failed: '.$url);

            return new MockResponse(str_replace('token-marker', $token, $body), 0 === $status ? ['error' => 'unreachable'] : ['http_code' => $status, 'response_headers' => ['Retry-After: 60']]);
        });
        $key = AppKey::generate()->private;
        $jwt = new AppJwt('12345', $key, $clock);
        $tokens = new InstallationTokens(new InstallationTokenMinter($jwt, $http, new NullLogger()), '678', $clock);
        $calls = new GitHubCalls($http, FreshReadings::at($clock), $tokens);
        $readBack = new InstallationReadBack(new InstallationReader($jwt, $tokens, $calls), ExpectedInstallation::fromSettings('contents:write,pull_requests:write,workflows:write', 'acme/widget,acme/gadget'), new NullLogger());
        $push = $this->createMock(ArchivedHeadPush::class);
        $push->expects($this->never())->method('push');
        $ignored = ini_set('zend.exception_ignore_args', '0');

        try {
            new GitHubForgeBranches(new RepositoryAddress('acme', 'widget'), new GitHubBranchCalls($calls, new CheckedInstallationTokens($readBack, $tokens), new NextLinks()), $push)->restore($this->restore());
            self::fail('A restore whose call failed must not land.');
        } catch (ForgeRateLimited|ForgeWriteFailed $failure) {
            $this->assertNoneInTheTracesOf($failure, substr($key, 40, 40), $token, ...array_filter($proofs, is_string(...)));
        } finally {
            ini_set('zend.exception_ignore_args', (string) $ignored);
        }
    }

    public function testARestoreWhosePushIsRefusedFailsAsAWrite(): void
    {
        $push = self::createStub(ArchivedHeadPush::class);
        $push->method('push')->willThrowException(BranchNotPushed::because('the remote refused the restore of intakt/7-old (git push exited with 1)'));

        $this->expectExceptionObject(new ForgeWriteFailed('The branch "intakt/7-old" was not restored: The branch was not pushed: the remote refused the restore of intakt/7-old (git push exited with 1)'));

        $this->forge($push)->restore($this->restore());
    }

    #[TestWith([RemoteWrite::Unknown, '. The push may have created the branch; nothing was removed.'])]
    #[TestWith([RemoteWrite::Created, '. The push created the branch; nothing was removed.'])]
    public function testARestoreThatFailsAfterItsPushRanSaysThatTheBranchMayBeLeft(RemoteWrite $write, string $left): void
    {
        $push = self::createStub(ArchivedHeadPush::class);
        $push->method('push')->willThrowException(BranchNotPushed::because('git ls-remote timed out', write: $write));

        $this->expectExceptionObject(new ForgeWriteFailed('The branch "intakt/7-old" was not restored: The branch was not pushed: git ls-remote timed out'.$left));

        $this->forge($push)->restore($this->restore());
    }

    public function testARestoreOfABranchNameWithADotLedPartSendsNoCallAndPushesNothing(): void
    {
        $push = $this->createMock(ArchivedHeadPush::class);
        $push->expects($this->never())->method('push');

        try {
            $this->forge($push)->restore(new BranchRestore('alpha', 'intakt/.hidden', new CommitId(self::HEAD)));
            self::fail('A branch name git never gives was restored.');
        } catch (ForgeWriteFailed) {
            self::assertSame([], $this->requests);
        }
    }

    /**
     * @param array<mixed> $options
     */
    private static function authorizationIn(array $options): string
    {
        $headers = $options['normalized_headers'] ?? null;
        $sent = is_array($headers) ? $headers['authorization'] ?? null : null;

        return is_array($sent) && is_string($sent[0] ?? null) ? $sent[0] : self::fail('A call was sent without a credential.');
    }

    // Only the frames inside Intakt and the libraries it calls, because the test's own frames hold the answers of the data provider.
    private function assertNoneInTheTracesOf(Throwable $failure, string ...$secrets): void
    {
        for ($shown = $failure; $shown instanceof Throwable; $shown = $shown->getPrevious()) {
            $own = array_find_key($shown->getTrace(), static fn (array $frame): bool => self::class === ($frame['class'] ?? null));
            self::assertIsInt($own);
            $trace = print_r(array_slice($shown->getTrace(), 0, $own), true);
            foreach ($secrets as $secret) {
                // Not the string assertion, because its failure message would print the whole trace, which is megabytes.
                self::assertFalse(str_contains($trace, $secret), $shown::class);
            }
        }
    }

    private function restore(): BranchRestore
    {
        return new BranchRestore('alpha', 'intakt/7-old', new CommitId(self::HEAD));
    }

    private function defaultBranchIs(string $name): void
    {
        $this->answers['GET '.self::REPOSITORY] = sprintf('{"node_id":"R_widgets","default_branch":"%s"}', $name);
    }

    private function branchPage(int $page): string
    {
        return self::REPOSITORY.'/branches?per_page=100&page='.$page;
    }

    private function forge(?ArchivedHeadPush $push = null): GitHubForgeBranches
    {
        $clock = new MockClock('2026-11-25 10:00:00 UTC');
        $identity = new RecordedInstallation($clock, 'installation-secret')->client();
        $jwt = new AppJwt('12345', AppKey::generate()->private, $clock);
        $tokens = new InstallationTokens(new InstallationTokenMinter($jwt, $identity, new NullLogger()), '678', $clock);
        $expected = ExpectedInstallation::fromSettings('contents:write,pull_requests:write,workflows:write', 'acme/widget,acme/gadget');
        $readings = FreshReadings::at($clock);
        $readBack = new InstallationReadBack(new InstallationReader($jwt, $tokens, new GitHubCalls($identity, $readings, $tokens)), $expected, new NullLogger());
        // Retrying as the scoped client is in the container, so a call that must not be retried shows it.
        $http = new RetryableHttpClient(new MockHttpClient($this->answer(...), 'https://api.github.com'), new GenericRetryStrategy(delayMs: 0), 2);

        return new GitHubForgeBranches(new RepositoryAddress('acme', 'widgets'), new GitHubBranchCalls(new GitHubCalls($http, $readings, $tokens), new CheckedInstallationTokens($readBack, $tokens), new NextLinks()), $push ?? self::createStub(ArchivedHeadPush::class));
    }

    private function pulls(int $page): string
    {
        return self::REPOSITORY.'/pulls?state=all&head=acme:intakt/7-old&sort=created&direction=desc&per_page=100&page='.$page;
    }

    // A `merged` state is scripted as closed with a merge moment, because GitHub has no such state.
    private function pull(string $state, string $head, string ...$labels): string
    {
        $mergedAt = 'merged' === $state ? '"2026-11-20T10:00:00Z"' : 'null';

        return sprintf('[{"state":"%s","merged_at":%s,"labels":%s,"head":{"sha":"%s"}}]', 'open' === $state ? 'open' : 'closed', $mergedAt, json_encode(array_map(static fn (string $label): array => ['name' => $label], $labels)), $head);
    }

    private function branch(): ForgeBranch
    {
        return $this->branchAt(self::HEAD);
    }

    private function branchAt(string $head): ForgeBranch
    {
        return new ForgeBranch('intakt/7-old', new CommitId($head), false, false, false);
    }

    private function defaultBranchAt(string $head): void
    {
        $this->defaultBranchIs('main');
        $this->answers['GET '.self::REPOSITORY.'/branches/main'] = $this->current('main', $head, 'true');
    }

    private function compare(int $page): string
    {
        return self::REPOSITORY.'/compare/'.self::BASE.'...'.self::HEAD.'?per_page=100&page='.$page;
    }

    private function commit(string $author, string $committer, string $sha = self::HEAD): string
    {
        return sprintf('{"sha":"%s","commit":{"author":{"email":"%s"},"committer":{"email":"%s"}}}', $sha, $author, $committer);
    }

    private function comparison(int $total, string ...$commits): string
    {
        return sprintf('{"total_commits":%d,"commits":[%s]}', $total, implode(',', $commits));
    }

    private function current(string $name, string $head, string $protected): string
    {
        return sprintf('{"name":"%s","commit":{"sha":"%s"},"protected":%s}', $name, $head, $protected);
    }

    /**
     * @param array<string, mixed> $options
     */
    private function answer(string $method, string $url, array $options): ResponseInterface
    {
        $this->requests[] = $method.' '.$url;
        if ($this->remote instanceof GitHubBranchOnDisk) {
            return $this->remote->answer($method, $url, is_string($options['body'] ?? null) ? $options['body'] : '');
        }

        $answer = $this->answers[$method.' '.$url] ?? '404';
        $headers = isset($this->links[$method.' '.$url]) ? ['Link: '.$this->links[$method.' '.$url]] : [];
        if ('unreachable' === $answer) {
            return new MockResponse('', ['error' => 'The host could not be reached.']);
        }

        // A 403 with an empty budget until an hour after the clock's moment, because a 429 with Retry-After would make the retrying client wait.
        if ('limited' === $answer) {
            return new MockResponse('', ['http_code' => 403, 'response_headers' => ['x-ratelimit-remaining: 0', 'x-ratelimit-reset: 1795604400']]);
        }

        return 1 === preg_match('/^\d{3}$/', $answer) ? new MockResponse('', ['http_code' => (int) $answer]) : new MockResponse($answer, ['response_headers' => $headers]);
    }
}
