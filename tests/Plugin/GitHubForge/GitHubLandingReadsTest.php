<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubForge;

use DateTimeImmutable;
use Intakt\Core\Review\Contract\Labels;
use Intakt\Plugin\Forge\Contract\BranchChangeState;
use Intakt\Plugin\Forge\Contract\BranchTip;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ChangeNotFound;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\LandingPullRequest;
use Intakt\Plugin\Forge\Contract\LandingTask;
use Intakt\Plugin\GitHubForge\Infrastructure\CheckedInstallationTokens;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubCalls;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubLandingReads;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubMoments;
use Intakt\Plugin\GitHubForge\Infrastructure\InstallationTokens;
use Intakt\Plugin\GitHubForge\Infrastructure\NextLinks;
use Intakt\Plugin\GitHubForge\Infrastructure\PartIssueCalls;
use Intakt\Plugin\GitHubForge\Infrastructure\PullRequestAddress;
use Intakt\Plugin\GitHubForge\Infrastructure\RepositoryAddress;
use Intakt\Plugin\GitHubForge\Infrastructure\WatchedRepositories;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(GitHubLandingReads::class)]
#[UsesClass(PartIssueCalls::class)]
#[UsesClass(PullRequestAddress::class)]
#[UsesClass(RepositoryAddress::class)]
#[UsesClass(WatchedRepositories::class)]
#[UsesClass(GitHubCalls::class)]
#[UsesClass(GitHubMoments::class)]
#[UsesClass(CheckedInstallationTokens::class)]
#[UsesClass(InstallationTokens::class)]
#[UsesClass(NextLinks::class)]
#[UsesClass(Labels::class)]
#[UsesClass(LandingPullRequest::class)]
#[UsesClass(LandingTask::class)]
#[UsesClass(BranchTip::class)]
final class GitHubLandingReadsTest extends TestCase
{
    private const string PULL = 'https://github.com/acme/widgets/pull/8';
    private const string HEAD = '1111111111111111111111111111111111111111';
    private const string MAIN = 'a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1';

    private ScriptedGitHub $github;

    public function testAPullRequestIsReadWithItsStateHeadBaseEditTimeAndLabels(): void
    {
        $this->recordPull();

        $pull = $this->github->landingReads()->pullRequestOf('alpha', new ChangeId(self::PULL));

        self::assertEquals(new LandingPullRequest(BranchChangeState::Open, new CommitId(self::HEAD), 'main', new DateTimeImmutable('2026-12-19T09:00:00+00:00'), new Labels('hands-off'), null), $pull);
    }

    public function testTheBranchOfAPullRequestFromTheProjectsOwnRepositoryIsRead(): void
    {
        $this->recordPull(['head' => ['ref' => 'feature/widget', 'sha' => self::HEAD, 'repo' => ['full_name' => 'Acme/Widgets']]]);

        self::assertSame('feature/widget', $this->github->landingReads()->pullRequestOf('alpha', new ChangeId(self::PULL))->branch);
    }

    public function testAPullRequestFromAnotherRepositoryHasNoBranchIntaktMayPushTo(): void
    {
        $this->recordPull(['head' => ['ref' => 'feature/widget', 'sha' => self::HEAD, 'repo' => ['full_name' => 'someone/widgets']]]);

        self::assertNull($this->github->landingReads()->pullRequestOf('alpha', new ChangeId(self::PULL))->branch);
    }

    public function testAPullRequestWhoseSourceRepositoryNamesNothingFailsTheRead(): void
    {
        $this->recordPull(['head' => ['ref' => 'feature/widget', 'sha' => self::HEAD, 'repo' => ['id' => 1]]]);

        $this->expectException(ForgeReadFailed::class);

        $this->github->landingReads()->pullRequestOf('alpha', new ChangeId(self::PULL));
    }

    public function testAMergedPullRequestIsReadAsMerged(): void
    {
        $this->recordPull(['state' => 'closed', 'merged' => true]);

        self::assertSame(BranchChangeState::Merged, $this->github->landingReads()->pullRequestOf('alpha', new ChangeId(self::PULL))->state);
    }

    public function testAPullRequestOfAnotherRepositoryIsRefusedWithoutARead(): void
    {
        $this->github->unreachable = true;

        $this->expectException(ChangeNotFound::class);

        $this->github->landingReads()->pullRequestOf('alpha', new ChangeId('https://github.com/acme/gadget/pull/8'));
    }

    public function testAnAnswerForAnotherPullRequestFailsTheRead(): void
    {
        $this->recordPull(['number' => 9]);

        $this->expectException(ForgeReadFailed::class);

        $this->github->landingReads()->pullRequestOf('alpha', new ChangeId(self::PULL));
    }

    public function testAPullRequestAnswerWithoutItsBaseFailsTheRead(): void
    {
        $this->recordPull(['base' => []]);

        $this->expectException(ForgeReadFailed::class);

        $this->github->landingReads()->pullRequestOf('alpha', new ChangeId(self::PULL));
    }

    public function testAPullRequestAnswerWithAMalformedHeadFailsTheRead(): void
    {
        $this->recordPull(['head' => ['sha' => 'not-a-commit']]);

        $this->expectException(ForgeReadFailed::class);

        $this->github->landingReads()->pullRequestOf('alpha', new ChangeId(self::PULL));
    }

    public function testAPullRequestAnswerWithAnUnreadableEditTimeFailsTheRead(): void
    {
        $this->recordPull(['updated_at' => 'yesterday']);

        $this->expectException(ForgeReadFailed::class);

        $this->github->landingReads()->pullRequestOf('alpha', new ChangeId(self::PULL));
    }

    public function testALabelWithoutANameFailsTheRead(): void
    {
        $this->recordPull(['labels' => [['color' => 'ededed']]]);

        $this->expectException(ForgeReadFailed::class);

        $this->github->landingReads()->pullRequestOf('alpha', new ChangeId(self::PULL));
    }

    // Decoded without objects, `{}` would read as an empty list and hide a hands-off label.
    public function testPullRequestLabelsThatAreNoListFailTheRead(): void
    {
        $this->github->recorded['/repos/acme/widgets/pulls/8'] = str_replace('"labels":[{"id":1,"name":"hands-off","color":"ededed"}]', '"labels":{}', $this->pullAnswer());

        $this->expectException(ForgeReadFailed::class);

        $this->github->landingReads()->pullRequestOf('alpha', new ChangeId(self::PULL));
    }

    public function testTaskLabelsThatAreNoListFailTheRead(): void
    {
        $this->github->recorded['/repos/acme/widgets/issues/12'] = '{"number":12,"state":"open","updated_at":"2026-12-19T08:30:00Z","labels":{}}';

        $this->expectException(ForgeReadFailed::class);

        $this->github->landingReads()->taskOf('alpha', 12);
    }

    public function testATaskWithoutLabelsIsReadWithNone(): void
    {
        $this->recordIssue(['labels' => []]);

        self::assertEquals(new Labels(), $this->github->landingReads()->taskOf('alpha', 12)->labels);
    }

    public function testATaskIsReadWithItsStateEditTimeAndLabels(): void
    {
        $this->recordIssue();

        self::assertEquals(new LandingTask(true, new DateTimeImmutable('2026-12-19T08:30:00+00:00'), new Labels('ready')), $this->github->landingReads()->taskOf('alpha', 12));
    }

    public function testAClosedTaskIsReadAsClosed(): void
    {
        $this->recordIssue(['state' => 'closed']);

        self::assertFalse($this->github->landingReads()->taskOf('alpha', 12)->open);
    }

    public function testATaskAnswerWithAnUnknownStateFailsTheRead(): void
    {
        $this->recordIssue(['state' => 'locked']);

        $this->expectException(ForgeReadFailed::class);

        $this->github->landingReads()->taskOf('alpha', 12);
    }

    public function testAPullRequestAnsweredOnTheIssuePathIsNoTask(): void
    {
        $this->recordIssue(['pull_request' => ['url' => 'https://api.github.com/repos/acme/widgets/pulls/12']]);

        $this->expectException(ForgeReadFailed::class);

        $this->github->landingReads()->taskOf('alpha', 12);
    }

    public function testAnAnswerForAnotherIssueFailsTheTaskRead(): void
    {
        $this->recordIssue(['number' => 13]);

        $this->expectException(ForgeReadFailed::class);

        $this->github->landingReads()->taskOf('alpha', 12);
    }

    public function testMainIsTheRepositorysDefaultBranchAtItsTip(): void
    {
        $this->recordMain('trunk', 'trunk');

        self::assertEquals(new BranchTip('trunk', new CommitId(self::MAIN)), $this->github->landingReads()->mainOf('alpha'));
    }

    public function testAnAnswerForAnotherBranchFailsTheMainRead(): void
    {
        $this->recordMain('main', 'release');

        $this->expectException(ForgeReadFailed::class);

        $this->github->landingReads()->mainOf('alpha');
    }

    // Otherwise both main reads could agree on another repository's default branch and let a retargeted pull request through.
    public function testAnAnswerForAnotherRepositoryFailsTheMainRead(): void
    {
        $this->recordMain('release', 'release');
        $this->github->recorded['/repos/acme/widgets'] = json_encode(['full_name' => 'acme/gadget', 'default_branch' => 'release'], JSON_THROW_ON_ERROR);

        $this->expectException(ForgeReadFailed::class);

        $this->github->landingReads()->mainOf('alpha');
    }

    public function testARepositoryAnswerWithoutItsNameFailsTheMainRead(): void
    {
        $this->recordMain('main', 'main');
        $this->github->recorded['/repos/acme/widgets'] = '{"default_branch":"main"}';

        $this->expectException(ForgeReadFailed::class);

        $this->github->landingReads()->mainOf('alpha');
    }

    public function testARepositoryNamedInAnotherCaseIsTheWatchedOne(): void
    {
        $this->github->recorded['/repos/Acme/Widgets'] = json_encode(['full_name' => 'acme/widgets', 'default_branch' => 'main'], JSON_THROW_ON_ERROR);
        $this->github->recorded['/repos/Acme/Widgets/branches/main'] = json_encode(['name' => 'main', 'commit' => ['sha' => self::MAIN]], JSON_THROW_ON_ERROR);

        self::assertSame('main', $this->github->landingReads('Acme/Widgets')->mainOf('alpha')->name);
    }

    public function testARepositoryAnswerWithoutADefaultBranchFailsTheMainRead(): void
    {
        $this->github->recorded['/repos/acme/widgets'] = '{"full_name":"acme/widgets"}';

        $this->expectException(ForgeReadFailed::class);

        $this->github->landingReads()->mainOf('alpha');
    }

    public function testAListInsteadOfAnObjectFailsTheRead(): void
    {
        $this->github->recorded['/repos/acme/widgets/issues/12'] = '[]';

        $this->expectException(ForgeReadFailed::class);

        $this->github->landingReads()->taskOf('alpha', 12);
    }

    public function testAnAnswerThatIsNoJsonFailsTheRead(): void
    {
        $this->github->recorded['/repos/acme/widgets/issues/12'] = '<html>';

        $this->expectException(ForgeReadFailed::class);

        $this->github->landingReads()->taskOf('alpha', 12);
    }

    public function testAGitHubThatCannotBeReachedFailsTheRead(): void
    {
        $this->github->unreachable = true;

        $this->expectException(ForgeReadFailed::class);

        $this->github->landingReads()->mainOf('alpha');
    }

    protected function setUp(): void
    {
        $this->github = new ScriptedGitHub();
    }

    // Trimmed from https://docs.github.com/en/rest/pulls/pulls#get-a-pull-request
    /**
     * @param array<string, mixed> $changes
     */
    private function recordPull(array $changes = []): void
    {
        $this->github->recorded['/repos/acme/widgets/pulls/8'] = $this->pullAnswer($changes);
    }

    /**
     * @param array<string, mixed> $changes
     */
    private function pullAnswer(array $changes = []): string
    {
        return json_encode([
            'number' => 8,
            'state' => 'open',
            'merged' => false,
            'head' => ['ref' => 'feature/widget', 'sha' => self::HEAD],
            'base' => ['ref' => 'main', 'sha' => self::MAIN],
            'updated_at' => '2026-12-19T09:00:00Z',
            'labels' => [['id' => 1, 'name' => 'hands-off', 'color' => 'ededed']],
            ...$changes,
        ], JSON_THROW_ON_ERROR);
    }

    // Trimmed from https://docs.github.com/en/rest/issues/issues#get-an-issue
    /**
     * @param array<string, mixed> $changes
     */
    private function recordIssue(array $changes = []): void
    {
        $this->github->recorded['/repos/acme/widgets/issues/12'] = json_encode([
            'number' => 12,
            'state' => 'open',
            'updated_at' => '2026-12-19T08:30:00Z',
            'labels' => [['id' => 2, 'name' => 'ready']],
            ...$changes,
        ], JSON_THROW_ON_ERROR);
    }

    // Trimmed from https://docs.github.com/en/rest/branches/branches#get-a-branch
    private function recordMain(string $default, string $answered): void
    {
        $this->github->recorded['/repos/acme/widgets'] = json_encode(['full_name' => 'acme/widgets', 'default_branch' => $default], JSON_THROW_ON_ERROR);
        $this->github->recorded['/repos/acme/widgets/branches/'.$default] = json_encode(['name' => $answered, 'commit' => ['sha' => self::MAIN]], JSON_THROW_ON_ERROR);
    }
}
