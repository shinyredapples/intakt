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
use Intakt\Plugin\GitHubForge\Infrastructure\SteeringIdentities;
use Intakt\Plugin\GitHubForge\Infrastructure\TrustAnswers;
use Intakt\Plugin\GitHubForge\Infrastructure\WatchedRepositories;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(GitHubLandingReads::class)]
#[UsesClass(PartIssueCalls::class)]
#[UsesClass(PullRequestAddress::class)]
#[UsesClass(RepositoryAddress::class)]
#[UsesClass(WatchedRepositories::class)]
#[UsesClass(SteeringIdentities::class)]
#[UsesClass(TrustAnswers::class)]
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

        self::assertEquals(new LandingPullRequest(BranchChangeState::Open, new CommitId(self::HEAD), 'main', new DateTimeImmutable('2026-12-19T09:00:00+00:00'), new Labels('hands-off'), null, $pull->content, false, false), $pull);
    }

    public function testADraftIsReadAsOne(): void
    {
        $this->recordPull(['draft' => true]);

        self::assertTrue($this->github->landingReads()->pullRequestOf('alpha', new ChangeId(self::PULL))->isDraft);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function answersThatAreNoDraftState(): iterable
    {
        yield 'null' => [null];
        yield 'a number' => [0];
        yield 'a word' => ['false'];
    }

    // Refused instead of taken for ready, because a draft read as ready would land a pull request its owner parked.
    #[DataProvider('answersThatAreNoDraftState')]
    public function testAPullRequestAnswerWithoutABooleanDraftFailsTheRead(mixed $draft): void
    {
        $this->recordPull(['draft' => $draft]);

        $this->expectException(ForgeReadFailed::class);
        $this->expectExceptionMessageIsOrContains('"draft"');

        $this->github->landingReads()->pullRequestOf('alpha', new ChangeId(self::PULL));
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function editsOfAPullRequest(): iterable
    {
        yield 'the title' => [['title' => 'Another widget']];
        yield 'the text' => [['body' => 'Other words.']];
        yield 'the text removed' => [['body' => null]];
        yield 'back to a draft' => [['draft' => true]];
        yield 'locked' => [['locked' => true]];
        yield 'an assignee' => [['assignees' => [['login' => 'someone']]]];
        yield 'a comment' => [['comments' => 3]];
        yield 'a comment on a line' => [['review_comments' => 1]];
        yield 'a label' => [['labels' => [['id' => 1, 'name' => 'hands-off'], ['id' => 2, 'name' => 'later']]]];
        yield 'a milestone' => [['milestone' => ['title' => 'Later', 'open_issues' => 4]]];
    }

    /**
     * @param array<string, mixed> $edit
     */
    #[DataProvider('editsOfAPullRequest')]
    public function testAnEditOfThePullRequestChangesItsContent(array $edit): void
    {
        self::assertNotSame($this->contentAfter([]), $this->contentAfter($edit));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, array<string, mixed>}>
     */
    public static function changesThatAreNoEdit(): iterable
    {
        yield 'a push' => [[], ['head' => ['ref' => 'feature/widget', 'sha' => self::MAIN], 'updated_at' => '2026-12-19T10:00:01Z', 'commits' => 4, 'mergeable' => null, 'mergeable_state' => 'unknown']];
        yield 'a new color of its label' => [[], ['labels' => [['id' => 1, 'name' => 'hands-off', 'color' => '000000']]]];
        yield 'another issue closed in its milestone' => [['milestone' => ['title' => 'Later', 'open_issues' => 4]], ['milestone' => ['title' => 'Later', 'open_issues' => 3]]];
    }

    /**
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     */
    #[DataProvider('changesThatAreNoEdit')]
    public function testAPushOrAChangeElsewhereKeepsTheContentOfThePullRequest(array $before, array $after): void
    {
        self::assertSame($this->contentAfter($before), $this->contentAfter($after));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function contentFields(): iterable
    {
        foreach (['title', 'body', 'draft', 'locked', 'assignees', 'comments', 'review_comments', 'milestone'] as $field) {
            yield $field => [$field];
        }
    }

    #[DataProvider('contentFields')]
    public function testAPullRequestAnswerWithoutAPartOfItsContentFailsTheRead(string $field): void
    {
        $answer = json_decode($this->pullAnswer(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($answer);
        unset($answer[$field]);
        $this->github->recorded['/repos/acme/widgets/pulls/8'] = json_encode($answer, JSON_THROW_ON_ERROR);

        $this->expectException(ForgeReadFailed::class);
        $this->expectExceptionMessageIsOrContains('"'.$field.'"');

        $this->github->landingReads()->pullRequestOf('alpha', new ChangeId(self::PULL));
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

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function authors(): iterable
    {
        yield 'Intakt itself' => ['Intakt[bot]', true];
        yield 'a dependency bot' => ['dependabot[bot]', false];
        yield 'the Maintainer\'s App' => [RecordedTrust::MAINTAINER_SLUG.'[bot]', false];
        yield 'a person' => ['someone', false];
        yield 'a person named like Intakt' => ['Intakt', false];
    }

    // The Maintainer's App too, because its pull requests land by the forge's merge call like a person's.
    #[DataProvider('authors')]
    public function testOnlyAPullRequestOfThisAppIsOpenedByIntakt(string $author, bool $openedByIntakt): void
    {
        $this->recordPull(['user' => ['login' => $author]]);

        self::assertSame($openedByIntakt, $this->github->landingReads(maintainerSlug: RecordedTrust::MAINTAINER_SLUG)->pullRequestOf('alpha', new ChangeId(self::PULL))->openedByIntakt);
    }

    public function testAPullRequestAnswerWithoutItsAuthorFailsTheRead(): void
    {
        $this->recordPull(['user' => null]);

        $this->expectException(ForgeReadFailed::class);
        $this->expectExceptionMessageIsOrContains('"user.login"');

        $this->github->landingReads()->pullRequestOf('alpha', new ChangeId(self::PULL));
    }

    // Read as neither, because a bot taken for Intakt would have its head moved onto main.
    public function testABotThatCannotBeToldFromIntaktFailsTheRead(): void
    {
        $this->github->appSlug = null;
        $this->recordPull(['user' => ['login' => 'dependabot[bot]']]);

        $this->expectException(ForgeReadFailed::class);
        $this->expectExceptionMessageIsOrContains('could not be checked against this App');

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

    /**
     * @param array<string, mixed> $changes
     */
    private function contentAfter(array $changes): string
    {
        $this->recordPull($changes);

        return $this->github->landingReads()->pullRequestOf('alpha', new ChangeId(self::PULL))->content;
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
            'user' => ['login' => 'someone'],
            'head' => ['ref' => 'feature/widget', 'sha' => self::HEAD],
            'base' => ['ref' => 'main', 'sha' => self::MAIN],
            'updated_at' => '2026-12-19T09:00:00Z',
            'labels' => [['id' => 1, 'name' => 'hands-off', 'color' => 'ededed']],
            'title' => 'Add a widget',
            'body' => 'Adds the widget.',
            'draft' => false,
            'locked' => false,
            'assignees' => [],
            'comments' => 2,
            'review_comments' => 0,
            'milestone' => null,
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
