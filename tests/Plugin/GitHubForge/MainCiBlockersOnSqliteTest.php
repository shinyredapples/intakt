<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubForge;

use Intakt\Core\Lanes\Domain\MainCiFailures;
use Intakt\Core\Lanes\UseCase\MarkMainCiBlockers\MarkMainCiBlockers;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Plugin\Forge\Contract\Blocker;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CiGateEvidence;
use Intakt\Plugin\Forge\Contract\CiRunOrigin;
use Intakt\Plugin\Forge\Contract\DefaultBranches;
use Intakt\Plugin\Forge\Contract\FailedCiGate;
use Intakt\Plugin\Forge\Contract\FixClaim;
use Intakt\Plugin\Forge\Contract\ForgeBudgets;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\GitHubForge\Contract\GitHubForgeServices;
use Intakt\Plugin\GitHubForge\Contract\IssueHistories;
use Intakt\Plugin\GitHubForge\Contract\IssueReads;
use Intakt\Plugin\GitHubForge\Contract\SteeringAccounts;
use Intakt\Plugin\GitHubForge\Infrastructure\CheckedInstallationTokens;
use Intakt\Plugin\GitHubForge\Infrastructure\CheckSummary;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubBlockerMarks;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubCalls;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubCiGateEvidence;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubCiJobs;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubDefaultBranches;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubJobLogs;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubLabelWrites;
use Intakt\Plugin\GitHubForge\Infrastructure\OwedBlockerMarks;
use Intakt\Plugin\GitHubForge\Infrastructure\PullRequestAddress;
use Intakt\Plugin\GitHubForge\Infrastructure\RepositoryAddress;
use Intakt\Plugin\GitHubForge\Infrastructure\WatchedRepositories;
use Intakt\Plugin\WorkSource\Contract\OpenTask;
use Intakt\Plugin\WorkSource\Contract\OpenWork;
use Intakt\Plugin\WorkSource\Contract\TaskChange;
use Intakt\Plugin\WorkSource\Contract\TaskPriority;
use Intakt\Plugin\WorkSource\Contract\WorkSource;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Support\KernelTestCase;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Uri\Rfc3986\Uri;

// Blocker marking as the SQLite test install wires GitHub, scripted in the shape of the advisory case (#4870 the issue, #4871 its fix, #4872 an unrelated change), so the whole path from main's CI to both labels is proven over HTTP.
#[CoversClass(MarkMainCiBlockers::class)]
#[CoversClass(MainCiFailures::class)]
#[CoversClass(GitHubBlockerMarks::class)]
#[CoversClass(GitHubDefaultBranches::class)]
#[CoversClass(FixClaim::class)]
#[CoversClass(Blocker::class)]
#[CoversClass(OwedBlockerMarks::class)]
#[CoversClass(GitHubLabelWrites::class)]
#[UsesClass(GitHubCiGateEvidence::class)]
#[UsesClass(GitHubCiJobs::class)]
#[UsesClass(CheckSummary::class)]
#[UsesClass(GitHubJobLogs::class)]
#[UsesClass(GitHubCalls::class)]
#[UsesClass(PullRequestAddress::class)]
#[UsesClass(RepositoryAddress::class)]
#[UsesClass(WatchedRepositories::class)]
#[UsesClass(FailedCiGate::class)]
#[UsesClass(CiRunOrigin::class)]
final class MainCiBlockersOnSqliteTest extends KernelTestCase
{
    private const array SETTINGS = [
        'GITHUB_APP_ID' => '12345',
        'GITHUB_APP_INSTALLATION_ID' => '678',
        'GITHUB_APP_PERMISSIONS' => 'contents:write,pull_requests:write,workflows:write',
        'GITHUB_APP_REPOSITORIES' => 'acme/widget,acme/gadget',
    ];

    private const string PRIVATE_KEY = 'GITHUB_APP_PRIVATE_KEY';
    private const string MAIN_HEAD = '4870aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const string OLDER_MAIN_HEAD = '4870bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
    private const string NEWER_MAIN_HEAD = '4870cccccccccccccccccccccccccccccccccccc';
    private const string PULL_4871 = 'https://github.com/acme/widget/pull/4871';
    private const string PULL_4872 = 'https://github.com/acme/widget/pull/4872';
    private const string LOGS = 'https://logs.example.test/job/';
    private const string UPDATED = '2026-12-11T08:00:00Z';

    /** @var array<string, string> */
    private array $answers = [];

    /** @var list<string> */
    private array $requests = [];

    /** @var list<string> */
    private array $refusedWrites = [];

    /** @var list<string> */
    private array $unlabeledWrites = [];

    /** @var list<string> */
    private array $limitedWrites = [];

    /** @var array<string, mixed> */
    private array $savedServer = [];

    /** @var array<string, mixed> */
    private array $savedEnv = [];

    public function testTheAuditGateFailingInMainsOwnCiMarksTheAdvisoryIssueAndItsFixButNotTheUnrelatedChange(): void
    {
        $this->answers = [...$this->mainFailing('audit'), ...$this->advisoryIssueClaimedBy(RecordedTrust::WRITER), ...$this->unrelatedIssue()];

        $this->blockers()->markIn('widget');

        self::assertSame(['label 4871 blocker', 'label 4870 blocker'], $this->writes());
        self::assertSame(['issue 4870', 'history 4870', 'issue 4872'], array_values(array_filter($this->requests, static fn (string $request): bool => 1 === preg_match('/^(issue|history) /', $request))));
    }

    public function testTheAuditGateFailingOnlyOnTheFixesOwnHeadLeavesTheIssueAndThePullRequestUnmarked(): void
    {
        $this->answers = [
            ...$this->mainAt(self::MAIN_HEAD),
            'runs/'.self::MAIN_HEAD => $this->listing('workflow_runs', [
                $this->workflowRun(901, self::MAIN_HEAD, 'success'),
                [...$this->workflowRun(902, self::MAIN_HEAD, 'failure'), 'event' => 'pull_request', 'head_branch' => 'fix/advisory', 'pull_requests' => [['number' => 4871]]],
            ]),
            ...$this->advisoryIssueClaimedBy(RecordedTrust::WRITER),
        ];

        $this->blockers()->markIn('widget');

        self::assertSame([], $this->writes());
        self::assertNotContains('issue 4870', $this->requests);
    }

    public function testTheAuditGateFailingOnAnOlderMainCommitLeavesBothUnmarked(): void
    {
        $this->answers = [
            ...$this->mainAt(self::MAIN_HEAD),
            'runs/'.self::MAIN_HEAD => $this->listing('workflow_runs', [$this->workflowRun(911, self::OLDER_MAIN_HEAD, 'failure')]),
            ...$this->advisoryIssueClaimedBy(RecordedTrust::WRITER),
        ];

        $this->blockers()->markIn('widget');

        self::assertSame([], $this->writes());
    }

    public function testAClaimAppliedByAnAccountWithoutWriteAccessMarksNothing(): void
    {
        $this->answers = [...$this->mainFailing('audit'), ...$this->advisoryIssueClaimedBy(RecordedTrust::READ)];

        $this->blockers()->markIn('widget');

        self::assertSame([], $this->writes());
    }

    public function testAClaimOfAnotherGateThanTheOneFailingOnMainMarksNothing(): void
    {
        $this->answers = [...$this->mainFailing('tests'), ...$this->advisoryIssueClaimedBy(RecordedTrust::WRITER)];

        $this->blockers()->markIn('widget');

        self::assertSame([], $this->writes());
    }

    public function testABlockerLabelPutOnTheIssueByHandStillMarksThePullRequest(): void
    {
        $this->answers = [...$this->mainFailing('audit'), ...$this->advisoryIssueClaimedBy(RecordedTrust::WRITER, 'blocker')];

        $this->blockers()->markIn('widget');

        self::assertSame(['label 4871 blocker', 'label 4870 blocker'], $this->writes());
    }

    public function testAPullRequestMarkRefusedByGitHubIsMadeOnTheNextTickWithTheIssue(): void
    {
        $this->answers = [...$this->mainFailing('audit'), ...$this->advisoryIssueClaimedBy(RecordedTrust::WRITER)];
        $this->refusedWrites = ['4871'];

        $this->blockers()->markIn('widget');
        $first = $this->writes();
        $this->refusedWrites = [];
        $this->requests = [];
        $this->blockers()->markIn('widget');

        self::assertSame([['label 4871 blocker'], ['label 4871 blocker', 'label 4870 blocker']], [$first, $this->writes()]);
    }

    public function testALabelWriteAnsweredWithoutTheBlockerLabelFails(): void
    {
        $this->unlabeledWrites = ['4871'];

        $this->expectExceptionObject(new ForgeWriteFailed('GitHub answered the write of the blocker label without that label.'));

        $this->marks()->mark('widget', new Blocker(new FixClaim(4870, 'audit'), new ChangeId(self::PULL_4871)));
    }

    public function testAnIssueAnsweredWithoutTheBlockerLabelLeavesItsMarkOwed(): void
    {
        $this->answers = [...$this->mainFailing('audit'), ...$this->advisoryIssueClaimedBy(RecordedTrust::WRITER)];
        $this->unlabeledWrites = ['4870'];
        $blockers = $this->blockers();
        $blockers->markIn('widget');
        $this->unlabeledWrites = [];
        $this->requests = [];
        $this->answers = $this->mainGreenAt(self::NEWER_MAIN_HEAD);

        $blockers->markIn('widget');

        self::assertSame(['label 4870 blocker'], $this->writes());
    }

    public function testAnIssueMarkRefusedAfterItsPullRequestsIsMadeOnceMainIsGreenAgain(): void
    {
        $this->answers = [...$this->mainFailing('audit'), ...$this->advisoryIssueClaimedBy(RecordedTrust::WRITER), ...$this->unrelatedIssue()];
        $this->refusedWrites = ['4870'];
        $blockers = $this->blockers();
        $blockers->markIn('widget');
        $first = $this->writes();
        $this->refusedWrites = [];
        $this->requests = [];
        $this->answers = $this->mainGreenAt(self::NEWER_MAIN_HEAD);

        $blockers->markIn('widget');

        self::assertSame([['label 4871 blocker', 'label 4870 blocker'], ['label 4870 blocker']], [$first, $this->writes()]);
    }

    public function testAnIssueMarkRateLimitedAfterItsPullRequestsIsMadeOnceMainIsGreenAgain(): void
    {
        $this->answers = [...$this->mainFailing('audit'), ...$this->advisoryIssueClaimedBy(RecordedTrust::WRITER), ...$this->unrelatedIssue()];
        $this->limitedWrites = ['4870'];
        $blockers = $this->blockers();
        $blockers->markIn('widget');
        $first = $this->requests;
        $this->limitedWrites = [];
        $this->requests = [];
        $this->rateLimits()->clear();
        $this->answers = $this->mainGreenAt(self::NEWER_MAIN_HEAD);

        $blockers->markIn('widget');

        self::assertSame([['label 4871 blocker', 'label 4870 blocker'], ['label 4870 blocker']], [array_values(array_filter($first, static fn (string $request): bool => str_starts_with($request, 'label '))), $this->writes()]);
        self::assertNotContains('issue 4872', $first);
    }

    public function testAnIssueMarkRateLimitedRaisesTheRateLimit(): void
    {
        $this->limitedWrites = ['4870'];

        $this->expectException(ForgeRateLimited::class);

        $this->marks()->mark('widget', new Blocker(new FixClaim(4870, 'audit'), new ChangeId(self::PULL_4871)));
    }

    public function testADefaultBranchAnsweredUnderAnotherNameIsRefused(): void
    {
        $this->answers = [
            'repository' => json_encode(['default_branch' => 'main'], JSON_THROW_ON_ERROR),
            'branch/main' => json_encode(['name' => 'trunk', 'commit' => ['sha' => self::MAIN_HEAD], 'protected' => true], JSON_THROW_ON_ERROR),
        ];

        $this->expectExceptionObject(new ForgeReadFailed('GitHub answered another branch than the default branch "main".'));

        $this->defaultBranches()->pinnedOf('widget');
    }

    public function testADefaultBranchWhoseHeadIsNoCommitIdIsRefused(): void
    {
        $this->answers = [
            'repository' => json_encode(['default_branch' => 'main'], JSON_THROW_ON_ERROR),
            'branch/main' => json_encode(['name' => 'main', 'commit' => ['sha' => 'not-a-commit'], 'protected' => true], JSON_THROW_ON_ERROR),
        ];

        $this->expectExceptionObject(new ForgeReadFailed('GitHub answered a default branch head that is not a commit id.'));

        $this->defaultBranches()->pinnedOf('widget');
    }

    public function testAnOwedIssueMarkOnceMadeIsNotWrittenAgain(): void
    {
        $this->answers = [...$this->mainFailing('audit'), ...$this->advisoryIssueClaimedBy(RecordedTrust::WRITER)];
        $this->refusedWrites = ['4870'];
        $blockers = $this->blockers();
        $blockers->markIn('widget');
        $this->refusedWrites = [];
        $this->answers = $this->mainGreenAt(self::NEWER_MAIN_HEAD);
        $blockers->markIn('widget');
        $this->requests = [];

        $blockers->markIn('widget');

        self::assertSame([], $this->writes());
    }

    public function testAnOwedIssueMarkOfAnotherProjectIsNotWritten(): void
    {
        $owed = $this->owedFrom($this->scriptedContainer());
        $owed->owe('gadget', '/repos/acme/gadget/issues/4870', 'widget');

        self::assertSame([[], ['/repos/acme/gadget/issues/4870']], [$owed->of('widget'), $owed->of('gadget')]);
    }

    public function testAProjectOnAnotherForgeReadsNothingFromGitHub(): void
    {
        $this->blockers()->markIn('local');

        self::assertSame([], $this->requests);
    }

    public function testAPullRequestOfAnotherRepositoryIsNotMarked(): void
    {
        $this->expectExceptionObject(new ForgeWriteFailed('Pull request https://github.com/acme/gadget/pull/4871 is not in the repository of project widget, so it was not marked.'));

        $this->marks()->mark('widget', new Blocker(new FixClaim(4870, 'audit'), new ChangeId('https://github.com/acme/gadget/pull/4871')));
    }

    protected function setUp(): void
    {
        $this->savedServer = [];
        $this->savedEnv = [];
        foreach ([...self::SETTINGS, self::PRIVATE_KEY => AppKey::generate()->private] as $name => $value) {
            if (array_key_exists($name, $_SERVER)) {
                $this->savedServer[$name] = $_SERVER[$name];
            }
            if (array_key_exists($name, $_ENV)) {
                $this->savedEnv[$name] = $_ENV[$name];
            }
            $_SERVER[$name] = $_ENV[$name] = $value;
        }
    }

    protected function tearDown(): void
    {
        foreach ([...array_keys(self::SETTINGS), self::PRIVATE_KEY] as $name) {
            unset($_SERVER[$name], $_ENV[$name]);
        }
        $_SERVER = [...$_SERVER, ...$this->savedServer];
        $_ENV = [...$_ENV, ...$this->savedEnv];
        parent::tearDown();
    }

    /**
     * @return array<string, string>
     */
    private function mainFailing(string $gate): array
    {
        return [
            ...$this->mainAt(self::MAIN_HEAD),
            'runs/'.self::MAIN_HEAD => $this->listing('workflow_runs', [$this->workflowRun(921, self::MAIN_HEAD, 'failure')]),
            'jobs/921' => $this->listing('jobs', [$this->job(9921, 921)]),
            'log/9921' => $this->summaryLog(sprintf('{"result":"fail","failed":["%s"]}', $gate)),
        ];
    }

    /**
     * @return array<string, string>
     */
    private function mainGreenAt(string $head): array
    {
        return [...$this->mainAt($head), 'runs/'.$head => $this->listing('workflow_runs', [$this->workflowRun(931, $head, 'success')])];
    }

    /**
     * @return array<string, string>
     */
    private function mainAt(string $head): array
    {
        return [
            'repository' => json_encode(['default_branch' => 'main'], JSON_THROW_ON_ERROR),
            'branch/main' => json_encode(['name' => 'main', 'commit' => ['sha' => $head], 'protected' => true], JSON_THROW_ON_ERROR),
        ];
    }

    /**
     * @return array<string, string>
     */
    private function advisoryIssueClaimedBy(string $account, string ...$more): array
    {
        $labels = ['intakt', 'fixes:audit', ...$more];

        return [
            'issue/4870' => json_encode([
                'number' => 4870,
                'title' => 'Update the advised package',
                'body' => 'The audit gate fails on main.',
                'state' => 'open',
                'labels' => array_map(static fn (string $label): array => ['name' => $label], $labels),
                'user' => ['login' => RecordedTrust::WRITER],
                'updated_at' => self::UPDATED,
                'milestone' => null,
            ], JSON_THROW_ON_ERROR),
            'history/4870' => json_encode(['data' => ['repository' => ['issueOrPullRequest' => [
                '__typename' => 'Issue',
                'updatedAt' => self::UPDATED,
                'body' => 'The audit gate fails on main.',
                'author' => ['__typename' => 'User', 'login' => RecordedTrust::WRITER],
                'userContentEdits' => ['nodes' => []],
                'labels' => ['pageInfo' => ['hasNextPage' => false], 'nodes' => array_map(static fn (string $label): array => ['name' => $label], $labels)],
                'timelineItems' => ['pageInfo' => ['hasNextPage' => false], 'nodes' => array_map(static fn (string $label): array => [
                    '__typename' => 'LabeledEvent',
                    'actor' => ['__typename' => 'User', 'login' => 'fixes:audit' === $label ? $account : RecordedTrust::WRITER],
                    'label' => ['name' => $label],
                ], $labels)],
            ]]]], JSON_THROW_ON_ERROR),
        ];
    }

    /**
     * @return array<string, string>
     */
    private function unrelatedIssue(): array
    {
        return ['issue/4872' => json_encode([
            'number' => 4872,
            'title' => 'An unrelated change',
            'body' => '',
            'state' => 'open',
            'labels' => [['name' => 'intakt']],
            'user' => ['login' => RecordedTrust::WRITER],
            'updated_at' => self::UPDATED,
            'milestone' => null,
        ], JSON_THROW_ON_ERROR)];
    }

    private function defaultBranches(): DefaultBranches
    {
        $branches = $this->scriptedContainer()->get('intakt.test.default_branches');
        self::assertInstanceOf(DefaultBranches::class, $branches);

        return $branches;
    }

    // Cleared to stand for the pause running out, because the test install keeps GitHub's pause in memory for the whole test.
    private function rateLimits(): CacheItemPoolInterface
    {
        $pool = self::getContainer()->get(GitHubForgeServices::RATE_LIMITS);
        self::assertInstanceOf(CacheItemPoolInterface::class, $pool);

        return $pool;
    }

    private function blockers(): MarkMainCiBlockers
    {
        $container = $this->scriptedContainer();
        $branches = $container->get('intakt.test.default_branches');
        $evidence = $container->get('intakt.test.ci_gate_evidence');
        self::assertInstanceOf(DefaultBranches::class, $branches);
        self::assertInstanceOf(CiGateEvidence::class, $evidence);

        $budgets = $container->get(ForgeBudgets::class);
        self::assertInstanceOf(ForgeBudgets::class, $budgets);

        return new MarkMainCiBlockers($branches, $evidence, $this->work(), $this->marksFrom($container), $budgets, new NullLogger());
    }

    /**
     * @return list<string>
     */
    private function writes(): array
    {
        return array_values(array_filter($this->requests, static fn (string $request): bool => str_starts_with($request, 'label ')));
    }

    // The log reader is rebuilt around a scripted download, because the container gives it a bare client of its own that no test can reach.
    private function scriptedContainer(): ContainerInterface
    {
        self::bootKernel();
        $container = self::getContainer();
        EmptyDatabase::rowsIn($container);
        $clock = $container->get(ClockInterface::class);
        self::assertInstanceOf(ClockInterface::class, $clock);
        $trust = new RecordedTrust($clock);
        $github = new MockHttpClient(fn (string $method, string $url, array $options): ResponseInterface => $this->github($trust, $method, $url), 'https://api.github.com');
        $container->set('http_client', $github);
        $container->set('github.client', $github);
        $container->set(WatchedRepositories::class, new WatchedRepositories(['widget' => ['github' => 'acme/widget'], 'local' => ['repository' => 'local']]));
        $calls = $container->get(GitHubCalls::class);
        $tokens = $container->get(CheckedInstallationTokens::class);
        self::assertInstanceOf(GitHubCalls::class, $calls);
        self::assertInstanceOf(CheckedInstallationTokens::class, $tokens);
        $container->set(GitHubJobLogs::class, new GitHubJobLogs($calls, $tokens, new MockHttpClient($this->download(...))));

        return $container;
    }

    private function work(): WorkSource
    {
        $work = self::createStub(WorkSource::class);
        $work->method('openWork')->willReturn(new OpenWork([
            new OpenTask(4870, 'Update the advised package', TaskPriority::Normal, [], [new TaskChange(self::PULL_4871)]),
            new OpenTask(4872, 'An unrelated change', TaskPriority::Normal, [], [new TaskChange(self::PULL_4872)]),
            new OpenTask(4873, 'Not built yet', TaskPriority::Normal, []),
        ], []));

        return $work;
    }

    // Built from GitHub's own reads, because the test environment binds their contracts to recorded answers for the queue tests.
    private function marksFrom(ContainerInterface $container): GitHubBlockerMarks
    {
        $reads = $container->get('intakt.test.github_issue_reads');
        $histories = $container->get('intakt.test.github_issue_histories');
        $accounts = $container->get('intakt.test.github_steering_accounts');
        $writes = $container->get(GitHubLabelWrites::class);
        $repositories = $container->get(WatchedRepositories::class);
        self::assertInstanceOf(IssueReads::class, $reads);
        self::assertInstanceOf(IssueHistories::class, $histories);
        self::assertInstanceOf(SteeringAccounts::class, $accounts);
        self::assertInstanceOf(GitHubLabelWrites::class, $writes);
        self::assertInstanceOf(WatchedRepositories::class, $repositories);

        return new GitHubBlockerMarks($reads, $histories, $accounts, $writes, $repositories, $this->owedFrom($container));
    }

    private function owedFrom(ContainerInterface $container): OwedBlockerMarks
    {
        $ledger = $container->get(Ledger::class);
        self::assertInstanceOf(Ledger::class, $ledger);

        return new OwedBlockerMarks($ledger);
    }

    private function marks(): GitHubBlockerMarks
    {
        return $this->marksFrom($this->scriptedContainer());
    }

    private function github(RecordedTrust $trust, string $method, string $url): ResponseInterface
    {
        $address = new Uri($url);
        $path = $address->getPath();
        $route = match (true) {
            '/repos/acme/widget' === $path => 'repository',
            '/repos/acme/widget/branches/main' === $path => 'branch/main',
            '/repos/acme/widget/actions/runs' === $path => $this->runsRoute((string) $address->getQuery()),
            1 === preg_match('#^/repos/acme/widget/actions/runs/(\d+)/jobs$#', $path, $run) => 'jobs/'.$run[1],
            1 === preg_match('#^/repos/acme/widget/actions/jobs/(\d+)/logs$#', $path, $job) => 'logs/'.$job[1],
            1 === preg_match('#^/repos/acme/widget/issues/(\d+)/labels$#', $path, $labeled) && 'POST' === $method => 'label/'.$labeled[1],
            1 === preg_match('#^/repos/acme/widget/issues/(\d+)$#', $path, $issue) => 'issue/'.$issue[1],
            '/graphql' === $path => 'history/4870',
            default => null,
        };

        return null === $route ? $trust->answer($url, []) : $this->answer($route);
    }

    private function runsRoute(string $query): string
    {
        parse_str($query, $parameters);

        return 'runs/'.(is_string($parameters['head_sha'] ?? null) ? $parameters['head_sha'] : '');
    }

    private function answer(string $route): MockResponse
    {
        [$kind, $key] = explode('/', $route, 2) + [1 => ''];
        $this->requests[] = match ($kind) {
            'label' => 'label '.$key.' blocker',
            default => $kind.' '.$key,
        };

        return match ($kind) {
            'logs' => new MockResponse('', ['http_code' => 302, 'response_headers' => ['Location' => self::LOGS.$key]]),
            'label' => $this->labelAnswer($key),
            'issue' => new MockResponse($this->answers[$route] ?? '{"message":"Not Found"}', ['http_code' => isset($this->answers[$route]) ? 200 : 404]),
            default => new MockResponse($this->answers[$route] ?? throw new LogicException('No scripted answer for '.$route)),
        };
    }

    private function labelAnswer(string $issue): MockResponse
    {
        if (in_array($issue, $this->limitedWrites, true)) {
            return new MockResponse('{"message":"API rate limit exceeded"}', ['http_code' => 429, 'response_headers' => ['Retry-After' => '60']]);
        }

        $labels = in_array($issue, $this->unlabeledWrites, true) ? [] : [['name' => 'intakt'], ['name' => 'blocker']];

        return new MockResponse(json_encode($labels, JSON_THROW_ON_ERROR), ['http_code' => in_array($issue, $this->refusedWrites, true) ? 502 : 200]);
    }

    private function download(string $method, string $url): ResponseInterface
    {
        $key = 'log/'.substr($url, strlen(self::LOGS));

        return new MockResponse($this->answers[$key] ?? throw new LogicException('No scripted answer for '.$key));
    }

    /**
     * @return array<string, mixed>
     */
    private function workflowRun(int $id, string $head, string $conclusion): array
    {
        return [
            'id' => $id,
            'workflow_id' => 10,
            'run_number' => $id - 900,
            'run_attempt' => 1,
            'event' => 'push',
            'head_branch' => 'main',
            'head_sha' => $head,
            'status' => 'completed',
            'conclusion' => $conclusion,
            'created_at' => '2026-12-11T09:00:00Z',
            'pull_requests' => [],
        ];
    }

    /**
     * @param list<array<mixed>> $entries
     */
    private function listing(string $key, array $entries): string
    {
        return json_encode(['total_count' => count($entries), $key => $entries], JSON_THROW_ON_ERROR);
    }

    /**
     * @return array<string, mixed>
     */
    private function job(int $id, int $run): array
    {
        $step = ['name' => 'Run the gates', 'number' => 12, 'status' => 'completed', 'conclusion' => 'failure', 'started_at' => '2026-12-11T08:59:00Z', 'completed_at' => '2026-12-11T09:09:00Z'];

        return ['id' => $id, 'run_id' => $run, 'run_attempt' => 1, 'name' => 'check', 'status' => 'completed', 'conclusion' => 'failure', 'steps' => [$step]];
    }

    private function summaryLog(string $summary): string
    {
        return "2026-12-11T08:59:00.0000000Z ##[group]Run set -eu\n"
            ."2026-12-11T08:59:00.0010000Z   \"\$CI_IMAGE\" sh /workspace/.github/ci/run-on-copy.sh bin/check \"\$@\"\n"
            ."2026-12-11T08:59:00.0020000Z ##[endgroup]\n"
            ."2026-12-11T09:00:00.0000000Z {$summary}\n"
            ."2026-12-11T09:09:00.0000000Z ##[error]Process completed with exit code 1.\n";
    }
}
