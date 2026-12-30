<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys\Support;

use Intakt\Core\Build\UseCase\RunBuildJob\RunBuildJob;
use Intakt\Plugin\Forge\Contract\ChangeOpening;
use Intakt\Plugin\Forge\Contract\ChangeText;
use Intakt\Plugin\Forge\Contract\ProposedChange;
use Intakt\Tests\Plugin\GitHubForge\AppKey;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\Process\Exception\ProcessFailedException;

// Each request goes through a client of its own, because every worker of a journey is a new process that shares only the folder.
#[CoversClass(ScriptedGitHub::class)]
#[UsesClass(ScriptedForge::class)]
#[UsesClass(TaskInstall::class)]
#[UsesClass(TaskRemote::class)]
#[UsesClass(AppKey::class)]
final class ScriptedGitHubTest extends TestCase
{
    private const string API = 'https://api.github.com';
    private const string REPOSITORY = '/repos/acme/alpha';
    private const string PULL_REQUEST = self::REPOSITORY.'/pulls/8';

    private TaskInstall $install;

    private string $head;

    public function testThePullRequestIsOpenAtTheHeadTheBuildPushedAndAsItWasAskedFor(): void
    {
        $pull = $this->asked('GET', self::PULL_REQUEST);

        self::assertSame(['open', false, null], [$pull['state'], $pull['merged'], $pull['merged_at']]);
        self::assertSame('Title', $pull['title']);
        self::assertSame(['ref' => 'intakt/issue-7', 'sha' => $this->head, 'repo' => ['full_name' => 'acme/alpha']], $pull['head']);
    }

    public function testThePullRequestIsMergedOnceMainHoldsItsHead(): void
    {
        $this->install->remote()->lines('update-ref', 'refs/heads/main', $this->head);

        $pull = $this->asked('GET', self::PULL_REQUEST);

        self::assertSame(['closed', true, '2026-12-19T10:00:00Z'], [$pull['state'], $pull['merged'], $pull['merged_at']]);
    }

    public function testAPullRequestNobodyOpenedIsNotAnswered(): void
    {
        new Filesystem()->remove($this->install->folder.'/opened-pull-requests.jsonl');

        $this->expectException(LogicException::class);
        $this->expectExceptionMessageMatches('#no recorded answer to GET '.self::PULL_REQUEST.'#');

        $this->asked('GET', self::PULL_REQUEST);
    }

    public function testTheTaskStaysClosedForTheNextProcessOnceItWasClosed(): void
    {
        self::assertSame('open', $this->asked('GET', ScriptedGitHub::TASK)['state']);

        $closed = $this->asked('PATCH', ScriptedGitHub::TASK, ['state' => 'closed', 'state_reason' => 'completed']);

        self::assertSame('closed', $closed['state']);
        self::assertSame('closed', $this->asked('GET', ScriptedGitHub::TASK)['state']);
    }

    public function testACommentIsListedAsTheAppsOwnAndMovesTheUpdateTimeOfItsThreadOnly(): void
    {
        $posted = $this->asked('POST', ScriptedGitHub::THREAD.'/comments', ['body' => 'Approved.']);

        self::assertSame('Approved.', $posted['body']);
        self::assertSame([$posted], $this->asked('GET', ScriptedGitHub::THREAD.'/comments'));
        self::assertSame(['id' => (int) ScriptedGitHub::APP_ID], $posted['performed_via_github_app']);
        self::assertSame('2026-12-19T10:00:00Z', $this->asked('GET', self::PULL_REQUEST)['updated_at']);
        self::assertSame(TaskInstall::RECORDED_AT, $this->asked('GET', ScriptedGitHub::TASK)['updated_at']);
    }

    public function testAnAddedLabelShowsOnThePullRequest(): void
    {
        $this->asked('POST', ScriptedGitHub::THREAD.'/labels', ['labels' => ['status:in-review']]);

        self::assertSame([['name' => 'status:in-review']], $this->asked('GET', self::PULL_REQUEST)['labels']);
    }

    public function testAStatusOfTheOpenedHeadIsKeptWithWhatItSaid(): void
    {
        $this->asked('POST', ScriptedGitHub::STATUSES.$this->head, ['state' => 'success']);

        self::assertSame(
            [['method' => 'POST', 'path' => self::REPOSITORY.'/statuses/'.$this->head, 'body' => ['state' => 'success'], 'at' => '2026-12-19T10:00:00Z']],
            ScriptedGitHub::writesIn($this->install->folder),
        );
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function unrecordedRequests(): iterable
    {
        yield 'another pull request' => ['GET', self::API.self::REPOSITORY.'/pulls/9'];
        yield 'another repository' => ['GET', self::API.'/repos/acme/beta'];
        yield 'another host' => ['GET', 'https://example.com'.self::PULL_REQUEST];
        yield 'an approval of another head' => ['POST', self::API.self::REPOSITORY.'/statuses/'.str_repeat('a', 40)];
        yield 'a merge by GitHub itself' => ['PUT', self::API.self::PULL_REQUEST.'/merge'];
        yield 'a removed label' => ['DELETE', self::API.self::REPOSITORY.'/issues/8/labels/keep'];
    }

    #[DataProvider('unrecordedRequests')]
    public function testARequestNothingIsRecordedForFailsAndKeepsNothing(string $method, string $url): void
    {
        try {
            $this->client()->request($method, $url);
            self::fail('the unrecorded request was answered');
        } catch (LogicException $refused) {
            self::assertStringContainsString('no recorded answer to '.$method, $refused->getMessage());
        }

        self::assertSame([], ScriptedGitHub::writesIn($this->install->folder));
    }

    public function testTheComparisonNamesTheMergeBaseAndTheFilesTheHeadAdds(): void
    {
        $compared = $this->asked('GET', self::REPOSITORY.'/compare/main...'.$this->head);

        self::assertSame(['sha' => $this->install->remote()->lines('rev-parse', 'main')[0]], $compared['merge_base_commit']);
        self::assertSame([['filename' => TaskRemote::FILE, 'status' => 'added']], $compared['files']);
    }

    public function testADeletedBranchIsGoneFromTheRemoteAndTheListing(): void
    {
        $answer = $this->asked('POST', '/graphql', $this->deletionAt($this->head));

        self::assertSame(['updateRefs' => ['clientMutationId' => 'once']], $answer['data']);
        self::assertSame(['main'], array_column($this->asked('GET', self::REPOSITORY.'/branches'), 'name'));
    }

    public function testABranchThatMovedOffTheNamedCommitIsNotDeleted(): void
    {
        try {
            $this->asked('POST', '/graphql', $this->deletionAt(str_repeat('a', 40)));
            self::fail('the moved branch was deleted');
        } catch (ProcessFailedException) {
            self::assertSame(['sha' => $this->head], $this->asked('GET', self::REPOSITORY.'/branches/intakt/issue-7')['commit']);
        }
    }

    protected function setUp(): void
    {
        $this->install = new TaskInstall(sys_get_temp_dir().'/intakt-scripted-github-'.bin2hex(random_bytes(6)));
        $this->install->prepare();
        $this->install->remote()->lines('fetch', '--quiet', $this->install->folder.'/job-output/'.RunBuildJob::BUNDLE, TaskInstall::BRANCH.':refs/heads/'.TaskInstall::BRANCH);
        new ScriptedForge(self::createStub(ChangeOpening::class), $this->install->folder)->openOrUpdate(new ProposedChange(TaskInstall::PROJECT, TaskInstall::BRANCH, 'main', new ChangeText('Title', 'Body')));
        $this->head = $this->install->passCiOfThePullRequest();
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->install->folder);
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<mixed>
     */
    private function asked(string $method, string $path, array $body = []): array
    {
        return $this->client()->request($method, self::API.$path, [] === $body ? [] : ['json' => $body])->toArray();
    }

    private function client(): MockHttpClient
    {
        return new MockHttpClient(new ScriptedGitHub($this->install->folder, new MockClock('2026-12-19 10:00:00', 'UTC')));
    }

    /**
     * @return array<string, mixed>
     */
    private function deletionAt(string $commit): array
    {
        return ['query' => 'mutation', 'variables' => ['input' => ['clientMutationId' => 'once', 'refUpdates' => [['name' => 'refs/heads/intakt/issue-7', 'beforeOid' => $commit]]]]];
    }
}
