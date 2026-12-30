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

    private MockClock $clock;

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

    public function testALabelAddedAfterACommentMovesTheUpdateTimeToTheLabel(): void
    {
        $this->asked('POST', ScriptedGitHub::THREAD.'/comments', ['body' => 'Approved.']);
        $this->clock->sleep(60);
        $this->asked('POST', ScriptedGitHub::THREAD.'/labels', ['labels' => ['status:in-review']]);

        self::assertSame('2026-12-19T10:01:00Z', $this->asked('GET', self::PULL_REQUEST)['updated_at']);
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

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function comparedHistories(): iterable
    {
        yield 'main with its own commit' => ['main', 'main', 'identical'];
        yield 'a change on top of main' => ['main', 'change', 'ahead'];
        yield 'an empty commit on top of main' => ['main', 'empty', 'ahead'];
        yield 'main with a change on top of it' => ['change', 'main', 'behind'];
        yield 'two commits on top of main' => ['empty', 'change', 'diverged'];
    }

    #[DataProvider('comparedHistories')]
    public function testTheComparisonTellsHowTheTwoHistoriesRelate(string $base, string $head, string $status): void
    {
        $remote = $this->install->remote();
        [$main] = $remote->lines('rev-parse', 'main');
        [$empty] = $remote->lines('-c', 'user.name=Builder', '-c', 'user.email=builder@example.com', 'commit-tree', 'main^{tree}', '-p', 'main', '-m', 'Change nothing');
        $commits = ['main' => $main, 'change' => $this->head, 'empty' => $empty];

        $compared = $this->asked('GET', self::REPOSITORY.'/compare/'.$commits[$base].'...'.$commits[$head]);

        self::assertSame([$status, ['sha' => $main]], [$compared['status'], $compared['merge_base_commit']]);
    }

    public function testADeletedBranchIsGoneFromTheRemoteAndTheListing(): void
    {
        $answer = $this->asked('POST', '/graphql', $this->deletion());

        self::assertSame(['updateRefs' => ['clientMutationId' => $this->head]], $answer['data']);
        self::assertSame(['main'], array_column($this->asked('GET', self::REPOSITORY.'/branches'), 'name'));
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function otherMutations(): iterable
    {
        $update = static fn (array $changed): array => ['variables' => ['input' => ['refUpdates' => [$changed]]]];

        yield 'another mutation' => [['query' => 'mutation ($input: DeleteRefInput!) { deleteRef(input: $input) { clientMutationId } }']];
        yield 'another repository' => [['variables' => ['input' => ['repositoryId' => 'R_beta']]]];
        yield 'a branch moved to another commit' => [$update(['afterOid' => str_repeat('a', 40)])];
        yield 'an update that names no new commit' => [$update(['afterOid' => null])];
        yield 'a deletion of main' => [$update(['name' => 'refs/heads/main'])];
        yield 'a branch that moved off the named commit' => [$update(['beforeOid' => str_repeat('a', 40)])];
        yield 'a deletion wherever the branch is' => [$update(['beforeOid' => str_repeat('0', 40)])];
        yield 'a second update' => [['variables' => ['input' => ['refUpdates' => [1 => ['name' => 'refs/heads/main', 'beforeOid' => str_repeat('a', 40), 'afterOid' => str_repeat('0', 40)]]]]]];
    }

    /**
     * @param array<string, mixed> $changed
     */
    #[DataProvider('otherMutations')]
    public function testAMutationThatIsNotTheRecordedDeletionLeavesTheRemoteAlone(array $changed): void
    {
        $remote = $this->install->remote();
        $before = $remote->lines('for-each-ref');

        try {
            $this->asked('POST', '/graphql', array_replace_recursive($this->deletion(), $changed));
            self::fail('the mutation was answered as a deletion');
        } catch (LogicException $refused) {
            self::assertStringContainsString('no recorded answer to POST /graphql', $refused->getMessage());
        }

        self::assertSame($before, $remote->lines('for-each-ref'));
    }

    public function testABranchThatIsAlreadyGoneIsNotDeletedAgain(): void
    {
        $this->asked('POST', '/graphql', $this->deletion());

        $this->expectException(LogicException::class);
        $this->expectExceptionMessageMatches('#no recorded answer to POST /graphql#');

        $this->asked('POST', '/graphql', $this->deletion());
    }

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-12-19 10:00:00', 'UTC');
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
        return new MockHttpClient(new ScriptedGitHub($this->install->folder, $this->clock));
    }

    /**
     * @return array<string, mixed>
     */
    private function deletion(): array
    {
        return [
            'query' => "mutation (\$input: UpdateRefsInput!) {\n  updateRefs(input: \$input) { clientMutationId }\n}",
            'variables' => ['input' => [
                'clientMutationId' => $this->head,
                'repositoryId' => 'R_alpha',
                'refUpdates' => [['name' => 'refs/heads/intakt/issue-7', 'beforeOid' => $this->head, 'afterOid' => str_repeat('0', 40)]],
            ]],
        ];
    }
}
