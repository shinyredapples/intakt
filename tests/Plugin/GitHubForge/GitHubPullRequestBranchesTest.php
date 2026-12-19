<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubForge;

use DateTimeImmutable;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ChangeNotFound;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeCredentialsRefused;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\GitHubForge\Contract\BranchPullRequest;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubCalls;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubMoments;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubPullRequestBranches;
use Intakt\Plugin\GitHubForge\Infrastructure\PullRequestAddress;
use Intakt\Plugin\GitHubForge\Infrastructure\RepositoryAddress;
use Intakt\Plugin\GitHubForge\Infrastructure\WatchedRepositories;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(GitHubPullRequestBranches::class)]
#[CoversClass(BranchPullRequest::class)]
#[UsesClass(RepositoryAddress::class)]
#[UsesClass(WatchedRepositories::class)]
#[UsesClass(GitHubMoments::class)]
#[UsesClass(GitHubCalls::class)]
#[UsesClass(PullRequestAddress::class)]
final class GitHubPullRequestBranchesTest extends TestCase
{
    private const string HEAD = 'cccccccccccccccccccccccccccccccccccccccc';

    public function testAPullRequestListedWithoutItsHeadCommitFailsTheListing(): void
    {
        $api = new RecordedIssueApi();
        $api->pages = [1 => $this->page([[...$this->pull(12, 'feat/7'), 'head' => ['ref' => 'feat/7', 'sha' => 'main']]])];

        self::assertSame('GitHub listed a pull request whose "head.sha" is no commit id.', $this->failureOf($api)->getMessage());
    }

    public function testAPullRequestListedWithoutItsAddressFailsTheListing(): void
    {
        $api = new RecordedIssueApi();
        $api->pages = [1 => $this->page([array_diff_key($this->pull(12, 'feat/7'), ['html_url' => true])])];

        self::assertSame('GitHub listed a pull request without "html_url".', $this->failureOf($api)->getMessage());
    }

    public function testAHeadGitHubCannotMergeConflictsWithItsBase(): void
    {
        $api = new RecordedIssueApi();
        $api->pages = [1 => $this->single(false)];

        self::assertTrue($api->pullRequestBranches()->conflictsWithBase('alpha', $this->listed()));
        self::assertSame(['GET https://api.github.com/repos/acme/widgets/pulls/12'], $api->requests);
    }

    public function testAHeadGitHubCanMergeDoesNotConflict(): void
    {
        $api = new RecordedIssueApi();
        $api->pages = [1 => $this->single(true)];

        self::assertFalse($api->pullRequestBranches()->conflictsWithBase('alpha', $this->listed()));
    }

    public function testAnAnswerGitHubHasNotWorkedOutYetFailsTheRead(): void
    {
        $api = new RecordedIssueApi();
        $api->pages = [1 => $this->single(null)];

        $this->expectExceptionObject(new ForgeReadFailed('GitHub has not said yet whether pull request #12 merges with its base.'));

        $api->pullRequestBranches()->conflictsWithBase('alpha', $this->listed());
    }

    public function testAnAnswerAboutAnotherHeadFailsTheRead(): void
    {
        $api = new RecordedIssueApi();
        $api->pages = [1 => $this->single(false, str_repeat('d', 40))];

        $this->expectExceptionObject(new ForgeReadFailed('GitHub holds pull request #12 on another head than the one asked about, so whether it conflicts with its base is not known.'));

        $api->pullRequestBranches()->conflictsWithBase('alpha', $this->listed());
    }

    public function testAPullRequestClosedSinceTheListingFailsTheConflictRead(): void
    {
        $api = new RecordedIssueApi();
        $api->pages = [1 => $this->single(false, state: 'closed')];

        $this->expectExceptionObject(new ForgeReadFailed('GitHub no longer shows pull request #12 open, so whether it conflicts with its base is not known.'));

        $api->pullRequestBranches()->conflictsWithBase('alpha', $this->listed());
    }

    public function testAConflictReadWithoutAStateFails(): void
    {
        $api = new RecordedIssueApi();
        $api->pages = [1 => json_encode([...$this->pull(12, 'feat/7'), 'mergeable' => false], JSON_THROW_ON_ERROR)];

        $this->expectExceptionObject(new ForgeReadFailed('GitHub listed a pull request without "state".'));

        $api->pullRequestBranches()->conflictsWithBase('alpha', $this->listed());
    }

    public function testARateLimitedConflictReadFailsAsRateLimited(): void
    {
        $api = new RecordedIssueApi();
        $api->pages = [1 => '429'];

        $this->expectException(ForgeRateLimited::class);

        $api->pullRequestBranches()->conflictsWithBase('alpha', $this->listed());
    }

    public function testGitHubsMergeableFalseReadsAsAConflictOfThatExactQueuedHead(): void
    {
        $api = new RecordedIssueApi();
        $api->pages = [1 => $this->single(false)];

        self::assertTrue($api->pullRequestBranches()->conflictsAtHead('alpha', new ChangeId('https://github.com/acme/widgets/pull/12'), new CommitId(self::HEAD)));
        self::assertSame(['GET https://api.github.com/repos/acme/widgets/pulls/12'], $api->requests);
    }

    public function testGitHubsMergeableTrueReadsAsNoConflictOfTheQueuedHead(): void
    {
        $api = new RecordedIssueApi();
        $api->pages = [1 => $this->single(true)];

        self::assertFalse($api->pullRequestBranches()->conflictsAtHead('alpha', new ChangeId('https://github.com/acme/widgets/pull/12'), new CommitId(self::HEAD)));
    }

    public function testAPullRequestIntoAnotherBranchThanTheDefaultOneDoesNotConflictWithMainThoughItConflictsWithItsBase(): void
    {
        $api = new RecordedIssueApi();
        $api->pages = [1 => json_encode([...$this->pull(12, 'feat/7'), 'state' => 'open', 'head' => ['ref' => 'feat/7', 'sha' => self::HEAD], 'base' => ['ref' => 'release/1.x', 'repo' => ['default_branch' => 'main']], 'mergeable' => false], JSON_THROW_ON_ERROR)];

        self::assertFalse($api->pullRequestBranches()->conflictsAtHead('alpha', new ChangeId('https://github.com/acme/widgets/pull/12'), new CommitId(self::HEAD)));
    }

    public function testAPullRequestIntoAnotherBranchThanTheDefaultOneThatGitHubHasNotWorkedOutYetFailsTheConflictRead(): void
    {
        $api = new RecordedIssueApi();
        $api->pages = [1 => json_encode([...$this->pull(12, 'feat/7'), 'state' => 'open', 'head' => ['ref' => 'feat/7', 'sha' => self::HEAD], 'base' => ['ref' => 'release/1.x', 'repo' => ['default_branch' => 'main']], 'mergeable' => null], JSON_THROW_ON_ERROR)];

        $this->expectExceptionObject(new ForgeReadFailed('GitHub has not said yet whether pull request #12 merges with its base.'));

        $api->pullRequestBranches()->conflictsAtHead('alpha', new ChangeId('https://github.com/acme/widgets/pull/12'), new CommitId(self::HEAD));
    }

    public function testAnAnswerWithoutItsBaseFailsTheConflictRead(): void
    {
        $api = new RecordedIssueApi();
        $api->pages = [1 => json_encode([...$this->pull(12, 'feat/7'), 'state' => 'open', 'head' => ['ref' => 'feat/7', 'sha' => self::HEAD], 'mergeable' => false], JSON_THROW_ON_ERROR)];

        $this->expectExceptionObject(new ForgeReadFailed('GitHub listed a pull request without "base.ref".'));

        $api->pullRequestBranches()->conflictsAtHead('alpha', new ChangeId('https://github.com/acme/widgets/pull/12'), new CommitId(self::HEAD));
    }

    public function testAnAnswerAboutAnotherHeadThanTheQueuedOneFailsTheConflictRead(): void
    {
        $api = new RecordedIssueApi();
        $api->pages = [1 => $this->single(false, str_repeat('d', 40))];

        $this->expectExceptionObject(new ForgeReadFailed('GitHub holds pull request #12 on another head than the one asked about, so whether it conflicts with its base is not known.'));

        $api->pullRequestBranches()->conflictsAtHead('alpha', new ChangeId('https://github.com/acme/widgets/pull/12'), new CommitId(self::HEAD));
    }

    public function testAQueuedHeadGitHubHasNotWorkedOutYetFailsTheConflictRead(): void
    {
        $api = new RecordedIssueApi();
        $api->pages = [1 => $this->single(null)];

        $this->expectExceptionObject(new ForgeReadFailed('GitHub has not said yet whether pull request #12 merges with its base.'));

        $api->pullRequestBranches()->conflictsAtHead('alpha', new ChangeId('https://github.com/acme/widgets/pull/12'), new CommitId(self::HEAD));
    }

    public function testAPullRequestOfAnotherRepositoryIsNotReadForAConflict(): void
    {
        $api = new RecordedIssueApi();

        $failure = null;
        try {
            $api->pullRequestBranches()->conflictsAtHead('alpha', new ChangeId('https://github.com/acme/gadgets/pull/12'), new CommitId(self::HEAD));
        } catch (ChangeNotFound $failure) {
        }

        self::assertInstanceOf(ChangeNotFound::class, $failure);
        self::assertSame([], $api->requests);
    }

    public function testEachOpenPullRequestIsListedWithItsBranchAuthorAndUpdateTime(): void
    {
        $api = new RecordedIssueApi();
        $api->pages = [1 => $this->page([$this->pull(12, 'feat/7-add-intake', 'bea')])];

        $listed = $api->pullRequestBranches()->openOf('alpha');

        self::assertEquals([new BranchPullRequest(12, 'feat/7-add-intake', 'bea', new DateTimeImmutable('2026-11-10T10:00:00Z'), 'Closes #7', 'https://github.com/acme/widgets/pull/12', new CommitId(self::HEAD))], $listed);
        self::assertSame(['GET https://api.github.com/repos/acme/widgets/pulls?state=open&per_page=100&page=1'], $api->requests);
    }

    public function testAPullRequestWithoutADescriptionIsListedWithAnEmptyBody(): void
    {
        $api = new RecordedIssueApi();
        $api->pages = [1 => $this->page([[...$this->pull(12, 'feat/7'), 'body' => null]])];

        self::assertSame('', $api->pullRequestBranches()->openOf('alpha')[0]->body);
    }

    public function testAPullRequestListedWithoutTheBodyKeyFailsTheListing(): void
    {
        $api = new RecordedIssueApi();
        $api->pages = [1 => $this->page([array_diff_key($this->pull(12, 'feat/7'), ['body' => true])])];

        self::assertSame('GitHub listed a pull request without "body".', $this->failureOf($api)->getMessage());
    }

    public function testAPullRequestWhoseBodyIsNotTextFailsTheListing(): void
    {
        $api = new RecordedIssueApi();
        $api->pages = [1 => $this->page([[...$this->pull(12, 'feat/7'), 'body' => ['Closes #7']]])];

        self::assertSame('GitHub listed a pull request without "body".', $this->failureOf($api)->getMessage());
    }

    public function testAFullPageIsFollowedByTheNextUntilAShortPage(): void
    {
        $api = new RecordedIssueApi();
        $api->pages = [1 => $this->page(array_map(fn (int $number): array => $this->pull($number, 'fix/'.$number), range(1, 100))), 2 => $this->page([$this->pull(101, 'fix/101')])];

        $listed = $api->pullRequestBranches()->openOf('alpha');

        self::assertSame(range(1, 101), array_map(static fn (BranchPullRequest $pull): int => $pull->number, $listed));
        self::assertCount(2, $api->requests);
    }

    public function testAPullRequestThatMovedOntoTheNextPageIsListedOnce(): void
    {
        $api = new RecordedIssueApi();
        $api->pages = [1 => $this->page(array_map(fn (int $number): array => $this->pull($number, 'fix/'.$number), range(1, 100))), 2 => $this->page([$this->pull(100, 'fix/100')])];

        self::assertCount(100, $api->pullRequestBranches()->openOf('alpha'));
    }

    public function testMoreFullPagesThanTheForgeReadsFailTheListing(): void
    {
        $api = new RecordedIssueApi();
        $api->pages = array_combine(range(1, 11), array_map(fn (int $page): string => $this->page(array_map(fn (int $number): array => $this->pull($number, 'fix/'.$number), range($page * 100 - 99, $page * 100))), range(1, 11)));

        self::assertSame('GitHub lists more open pull requests than this forge reads.', $this->failureOf($api)->getMessage());
        self::assertCount(10, $api->requests);
    }

    public function testADraftPullRequestIsListedAsADraft(): void
    {
        $api = new RecordedIssueApi();
        $api->pages = [1 => $this->page([[...$this->pull(12, 'feat/7'), 'draft' => true], $this->pull(13, 'feat/8')])];

        self::assertSame([true, false], array_map(static fn (BranchPullRequest $pull): bool => $pull->draft, $api->pullRequestBranches()->openOf('alpha')));
    }

    public function testAPullRequestListedWithoutItsDraftFlagFailsTheListing(): void
    {
        $api = new RecordedIssueApi();
        $api->pages = [1 => $this->page([array_diff_key($this->pull(12, 'feat/7'), ['draft' => true])])];

        self::assertSame('GitHub listed a pull request without "draft".', $this->failureOf($api)->getMessage());
    }

    public function testAPullRequestWithoutItsBranchFailsTheListing(): void
    {
        $api = new RecordedIssueApi();
        $api->pages = [1 => $this->page([[...$this->pull(12, 'feat/7'), 'head' => ['ref' => '']]])];

        self::assertSame('GitHub listed a pull request without "head.ref".', $this->failureOf($api)->getMessage());
    }

    public function testAPullRequestWithoutItsAuthorFailsTheListing(): void
    {
        $api = new RecordedIssueApi();
        $api->pages = [1 => $this->page([[...$this->pull(12, 'feat/7'), 'user' => null]])];

        self::assertSame('GitHub listed a pull request without "user.login".', $this->failureOf($api)->getMessage());
    }

    public function testAPullRequestWithoutANumberFailsTheListing(): void
    {
        $api = new RecordedIssueApi();
        $api->pages = [1 => $this->page([[...$this->pull(12, 'feat/7'), 'number' => '12']])];

        self::assertSame('GitHub listed a pull request without a number.', $this->failureOf($api)->getMessage());
    }

    public function testAnAnswerThatIsAnObjectFailsTheListing(): void
    {
        $api = new RecordedIssueApi();
        $api->pages = [1 => '{}'];

        self::assertSame('GitHub answered a listing of pull requests that is not a list.', $this->failureOf($api)->getMessage());
    }

    public function testAPageGitHubRefusesFailsTheListing(): void
    {
        $api = new RecordedIssueApi();
        $api->pages = [1 => '502'];

        self::assertSame('GitHub answered 502 to a read.', $this->failureOf($api)->getMessage());
    }

    public function testAPageGitHubAnswersUnauthorizedFailsTheListingAsRefusedCredentials(): void
    {
        $api = new RecordedIssueApi();
        $api->pages = [1 => '401'];

        self::assertInstanceOf(ForgeCredentialsRefused::class, $this->failureOf($api)->getPrevious());
    }

    public function testARateLimitedLaterPageFailsTheListingAsRateLimited(): void
    {
        $api = new RecordedIssueApi();
        $api->pages = [1 => $this->page(array_map(fn (int $number): array => $this->pull($number, 'fix/'.$number), range(1, 100))), 2 => '429'];

        $this->expectException(ForgeRateLimited::class);

        $api->pullRequestBranches()->openOf('alpha');
    }

    public function testAProjectWithoutARepositoryFailsBeforeAnyRead(): void
    {
        $api = new RecordedIssueApi();

        $failure = null;
        try {
            $api->pullRequestBranches()->openOf('beta');
        } catch (ForgeReadFailed $failure) {
        }

        self::assertInstanceOf(ForgeReadFailed::class, $failure);
        self::assertSame([], $api->requests);
    }

    /**
     * @return array<string, mixed>
     */
    private function pull(int $number, string $branch, string $author = 'ana'): array
    {
        return ['number' => $number, 'html_url' => 'https://github.com/acme/widgets/pull/'.$number, 'head' => ['ref' => $branch, 'sha' => self::HEAD], 'user' => ['login' => $author], 'updated_at' => '2026-11-10T10:00:00Z', 'body' => 'Closes #7', 'draft' => false];
    }

    private function single(?bool $mergeable, string $head = self::HEAD, string $state = 'open'): string
    {
        return json_encode([...$this->pull(12, 'feat/7'), 'state' => $state, 'head' => ['ref' => 'feat/7', 'sha' => $head], 'base' => ['ref' => 'main', 'repo' => ['default_branch' => 'main']], 'mergeable' => $mergeable], JSON_THROW_ON_ERROR);
    }

    private function listed(): BranchPullRequest
    {
        return new BranchPullRequest(12, 'feat/7', 'ana', new DateTimeImmutable('2026-11-10T10:00:00Z'), 'Closes #7', 'https://github.com/acme/widgets/pull/12', new CommitId(self::HEAD));
    }

    /**
     * @param list<array<string, mixed>> $pulls
     */
    private function page(array $pulls): string
    {
        return json_encode($pulls, JSON_THROW_ON_ERROR);
    }

    private function failureOf(RecordedIssueApi $api): ForgeReadFailed
    {
        try {
            $api->pullRequestBranches()->openOf('alpha');
        } catch (ForgeReadFailed $failed) {
            return $failed;
        }

        self::fail('The listing was expected to fail.');
    }
}
