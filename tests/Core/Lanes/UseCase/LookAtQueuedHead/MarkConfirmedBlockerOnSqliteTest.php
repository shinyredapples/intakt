<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\UseCase\LookAtQueuedHead;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Intakt\Core\Build\Contract\BuildStep;
use Intakt\Core\Build\Contract\BuildStepOutcome;
use Intakt\Core\Build\UseCase\ReworkPullRequest\TaskOfChange;
use Intakt\Core\Lanes\Domain\HeadLook;
use Intakt\Core\Lanes\Domain\PushedHead;
use Intakt\Core\Lanes\Domain\ReviewLaneHead;
use Intakt\Core\Lanes\Infrastructure\ReviewLaneHeads;
use Intakt\Core\Lanes\UseCase\LookAtQueuedHead\LookAtQueuedHead;
use Intakt\Core\Lanes\UseCase\LookAtQueuedHead\MarkConfirmedBlocker;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\GitHubForge\Infrastructure\CheckedInstallationTokens;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubBlockerMarks;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubCalls;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubCiGateEvidence;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubComparedPaths;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubJobLogs;
use Intakt\Plugin\GitHubForge\Infrastructure\WatchedRepositories;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Plugin\GitHubForge\AppKey;
use Intakt\Tests\Plugin\GitHubForge\RecordedTrust;
use Intakt\Tests\Support\KernelTestCase;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Uri\Rfc3986\Uri;

// The lane's look as the SQLite test install wires it, with the queued head's CI recorded and GitHub scripted in the shape of the advisory case (#4870 the issue, #4871 its pull request, #4872 another pull request), so detection from main's own CI and both marks are proven through the container.
#[CoversClass(MarkConfirmedBlocker::class)]
#[CoversClass(LookAtQueuedHead::class)]
#[CoversClass(GitHubComparedPaths::class)]
#[CoversClass(TaskOfChange::class)]
#[UsesClass(GitHubBlockerMarks::class)]
#[UsesClass(GitHubCiGateEvidence::class)]
#[UsesClass(ReviewLaneHeads::class)]
final class MarkConfirmedBlockerOnSqliteTest extends KernelTestCase
{
    private const array SETTINGS = [
        'GITHUB_APP_ID' => '12345',
        'GITHUB_APP_INSTALLATION_ID' => '678',
        'GITHUB_APP_PERMISSIONS' => 'contents:write,issues:write,pull_requests:write,workflows:write',
        'GITHUB_APP_REPOSITORIES' => 'acme/widget,acme/gadget',
    ];

    private const string PRIVATE_KEY = 'GITHUB_APP_PRIVATE_KEY';
    private const string RECORDING = 'WATCHER_RECORDING';
    private const string MAIN_HEAD = '4870aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const string FIX_HEAD = '4871cccccccccccccccccccccccccccccccccccc';
    private const string PULL_4871 = 'https://github.com/acme/widget/pull/4871';
    private const string LOGS = 'https://logs.example.test/job/';
    private const string MAIN_RUNS = 'runs?head_sha='.self::MAIN_HEAD;
    private const string FIX_RUNS = 'runs?head_sha='.self::FIX_HEAD;
    private const string COMPARISON = 'compare/'.self::MAIN_HEAD.'...'.self::FIX_HEAD;

    /** @var array<string, string> */
    private array $answers = [];

    /** @var list<string> */
    private array $requests = [];

    /** @var array<int, list<string>> */
    private array $labels = [];

    /** @var list<string> */
    private array $writes = [];

    private string $recording = '';

    /** @var array<string, mixed> */
    private array $savedServer = [];

    /** @var array<string, mixed> */
    private array $savedEnv = [];

    public function testAnAdvisoryFixWhoseAuditFailsOnMainGetsTheBlockerLabelOnItsIssueAndPullRequest(): void
    {
        $this->answers = [...$this->advisoryCase(), self::COMPARISON => $this->comparing('composer.lock', 'composer.json'), ...$this->lockFile('aaaa', 'bbbb')];

        $look = $this->lookAtTheFix('success');

        self::assertSame(HeadLook::Finished, $look);
        self::assertSame([4870 => ['intakt', 'blocker'], 4871 => ['intakt', 'blocker'], 4872 => ['intakt']], $this->labels);
        self::assertSame(['POST /repos/acme/widget/issues/4870/labels {"labels":["blocker"]}', 'POST /repos/acme/widget/issues/4871/labels {"labels":["blocker"]}'], $this->writes);
    }

    public function testAnAuditFailureOnlyOnThePullRequestsHeadLeavesBothUnmarkedAndMainUnread(): void
    {
        $this->answers = [
            'runs?head_sha='.self::FIX_HEAD => $this->listing('workflow_runs', [[...$this->workflowRun(871, self::FIX_HEAD, 'failure'), 'event' => 'pull_request', 'head_branch' => 'feat/4870-advisory', 'pull_requests' => [['number' => 4871]]]]),
            'jobs/871' => $this->listing('jobs', [$this->job(9871, 871, 'failure')]),
        ];

        $look = $this->lookAtTheFix('failure');

        self::assertSame(HeadLook::Failed, $look);
        self::assertSame([], $this->writes);
        self::assertNotContains(self::MAIN_RUNS, $this->requests);
        self::assertSame([4870 => ['intakt'], 4871 => ['intakt'], 4872 => ['intakt']], $this->labels);
    }

    public function testAGreenHeadThatLeavesTheLockFilesAsMainHasThemIsNotMarkedWhileMainFailsTheAudit(): void
    {
        $this->answers = [...$this->advisoryCase(), self::COMPARISON => $this->comparing('src/Widget.php', 'docs/user/README.md')];

        $this->lookAtTheFix('success');

        self::assertContains(self::COMPARISON, $this->requests);
        self::assertSame([], $this->writes);
    }

    public function testAGreenHeadIsNotComparedWhenMainPassesTheAudit(): void
    {
        $this->answers = $this->branches() + ['runs/'.self::MAIN_HEAD => $this->listing('workflow_runs', [$this->workflowRun(802, self::MAIN_HEAD, 'success')])];

        $this->lookAtTheFix('success');

        self::assertContains(self::MAIN_RUNS, $this->requests);
        self::assertNotContains(self::COMPARISON, $this->requests);
        self::assertSame([], $this->writes);
    }

    public function testAComparisonOfThreeHundredFilesMarksNothingBecauseALockFileMayBeCutOff(): void
    {
        $files = array_map(static fn (int $number): string => sprintf('src/File%d.php', $number), range(1, 299));
        $this->answers = [...$this->advisoryCase(), self::COMPARISON => $this->comparing('composer.lock', ...$files)];

        $this->lookAtTheFix('success');

        self::assertSame([], $this->writes);
    }

    public function testAComparisonOfTwoHundredNinetyNineFilesStillCounts(): void
    {
        $files = array_map(static fn (int $number): string => sprintf('src/File%d.php', $number), range(1, 298));
        $this->answers = [...$this->advisoryCase(), self::COMPARISON => $this->comparing('composer.lock', ...$files), ...$this->lockFile('aaaa', 'bbbb')];

        $this->lookAtTheFix('success');

        self::assertCount(2, $this->writes);
    }

    public function testALockFileRenamedAwayCountsAsChanged(): void
    {
        $this->answers = [...$this->advisoryCase(), self::COMPARISON => json_encode(['files' => [['filename' => 'old/composer.lock', 'previous_filename' => 'composer.lock', 'status' => 'renamed']]], JSON_THROW_ON_ERROR), ...$this->lockFile('aaaa', null)];

        $this->lookAtTheFix('success');

        self::assertCount(2, $this->writes);
    }

    public function testALockFileMainAndThePullRequestChangedAlikeSinceTheyPartedIsNotMarked(): void
    {
        $this->answers = [...$this->advisoryCase(), self::COMPARISON => $this->comparing('composer.lock'), ...$this->lockFile('aaaa', 'aaaa')];

        $this->lookAtTheFix('success');

        self::assertContains('contents/composer.lock@'.self::FIX_HEAD, $this->requests);
        self::assertSame([], $this->writes);
    }

    public function testAGateStepThatStartedBeforeMainFailedTheAuditIsNotMarkedAndNotCompared(): void
    {
        $this->answers = [...$this->advisoryCase('2026-12-11T09:08:59Z'), self::COMPARISON => $this->comparing('composer.lock'), ...$this->lockFile('aaaa', 'bbbb')];

        $this->lookAtTheFix('success');

        self::assertContains(self::FIX_RUNS, $this->requests);
        self::assertNotContains(self::COMPARISON, $this->requests);
        self::assertSame([], $this->writes);
    }

    public function testAGateStepThatStartedTheSecondMainFailedTheAuditCounts(): void
    {
        $this->answers = [...$this->advisoryCase('2026-12-11T09:09:00Z'), self::COMPARISON => $this->comparing('composer.lock'), ...$this->lockFile('aaaa', 'bbbb')];

        $this->lookAtTheFix('success');

        self::assertCount(2, $this->writes);
    }

    public function testAGreenWorkflowOnTheFixThatNeverRanTheAuditIsNotMarkedAndNotCompared(): void
    {
        $neverRanTheGates = [...$this->job(9871, 871, 'success'), 'steps' => [['name' => 'Lint the docs', 'number' => 9, 'status' => 'completed', 'conclusion' => 'success', 'started_at' => '2026-12-11T09:30:00Z']]];
        $this->answers = [...$this->advisoryCase(), 'jobs/871' => $this->listing('jobs', [$neverRanTheGates]), self::COMPARISON => $this->comparing('composer.lock'), ...$this->lockFile('aaaa', 'bbbb')];

        $this->lookAtTheFix('success');

        self::assertContains('jobs/871', $this->requests);
        self::assertNotContains(self::COMPARISON, $this->requests);
        self::assertSame([], $this->writes);
    }

    public function testAPullRequestNoBuildOpenedReadsNothingFromGitHub(): void
    {
        $this->answers = [...$this->advisoryCase(), self::COMPARISON => $this->comparing('composer.lock')];

        $this->queueTheFix('success');

        self::assertSame(HeadLook::Finished, $this->look()($this->queued()));
        self::assertSame([], $this->requests);
        self::assertSame([], $this->writes);
    }

    public function testASecondLookAtTheSameGreenHeadAsksMainNothing(): void
    {
        $this->answers = [...$this->advisoryCase(), self::COMPARISON => $this->comparing('composer.lock'), ...$this->lockFile('aaaa', 'bbbb')];
        $this->lookAtTheFix('success');
        $this->requests = [];

        $look = $this->look()($this->queued());

        self::assertSame(HeadLook::Finished, $look);
        self::assertSame([], $this->requests);
        self::assertCount(2, $this->writes);
    }

    protected function setUp(): void
    {
        $this->labels = [4870 => ['intakt'], 4871 => ['intakt'], 4872 => ['intakt']];
        $this->recording = sys_get_temp_dir().'/'.bin2hex(random_bytes(8)).'.recording.json';
        $this->savedServer = [];
        $this->savedEnv = [];
        foreach ([...self::SETTINGS, self::PRIVATE_KEY => AppKey::generate()->private, self::RECORDING => $this->recording] as $name => $value) {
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
        foreach ([...array_keys(self::SETTINGS), self::PRIVATE_KEY, self::RECORDING] as $name) {
            unset($_SERVER[$name], $_ENV[$name]);
        }
        $_SERVER = [...$_SERVER, ...$this->savedServer];
        $_ENV = [...$_ENV, ...$this->savedEnv];
        new Filesystem()->remove($this->recording);
        parent::tearDown();
    }

    // Main's gate step completed at 09:09:00, so a test can start the fix's own gate step on either side of main's failure.
    /**
     * @return array<string, string>
     */
    private function advisoryCase(string $fixGatesStarted = '2026-12-11T09:30:00Z'): array
    {
        $fixPassed = [...$this->job(9871, 871, 'success'), 'steps' => [['name' => 'Run the gates', 'number' => 12, 'status' => 'completed', 'conclusion' => 'success', 'started_at' => $fixGatesStarted, 'completed_at' => '2026-12-11T09:40:00Z']]];

        return $this->branches() + [
            'runs/'.self::MAIN_HEAD => $this->listing('workflow_runs', [$this->workflowRun(802, self::MAIN_HEAD, 'failure')]),
            'jobs/802' => $this->listing('jobs', [$this->job(9802, 802, 'failure')]),
            'log/9802' => (string) file_get_contents(__DIR__.'/../../../../Plugin/GitHubForge/Fixtures/gate_evidence/audit_failed.log'),
            'runs?head_sha='.self::FIX_HEAD => $this->listing('workflow_runs', [[...$this->workflowRun(871, self::FIX_HEAD, 'success'), 'event' => 'pull_request', 'head_branch' => 'feat/4870-advisory', 'pull_requests' => [['number' => 4871]]]]),
            'jobs/871' => $this->listing('jobs', [$fixPassed]),
        ];
    }

    private function comparing(string ...$paths): string
    {
        return json_encode(['files' => array_map(static fn (string $path): array => ['filename' => $path, 'status' => 'modified'], $paths)], JSON_THROW_ON_ERROR);
    }

    // Null leaves the blob unscripted, because GitHub answers 404 for a path a commit does not hold.
    /**
     * @return array<string, string>
     */
    private function lockFile(?string $onMain, ?string $onFix): array
    {
        return array_filter([
            'contents/composer.lock@'.self::MAIN_HEAD => null === $onMain ? null : json_encode(['type' => 'file', 'path' => 'composer.lock', 'sha' => $onMain], JSON_THROW_ON_ERROR),
            'contents/composer.lock@'.self::FIX_HEAD => null === $onFix ? null : json_encode(['type' => 'file', 'path' => 'composer.lock', 'sha' => $onFix], JSON_THROW_ON_ERROR),
        ], is_string(...));
    }

    private function lookAtTheFix(string $conclusion): HeadLook
    {
        $this->queueTheFix($conclusion);
        $this->recordTheBuildThatOpened();

        return $this->look()($this->queued());
    }

    /**
     * @return array<string, mixed>
     */
    private function workflowRun(int $id, string $head, string $conclusion): array
    {
        return [
            'id' => $id,
            'workflow_id' => 10,
            'path' => '.github/workflows/ci.yml',
            'run_number' => $id - 800,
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
    private function job(int $id, int $run, string $conclusion): array
    {
        $step = ['name' => 'Run the gates', 'number' => 12, 'status' => 'completed', 'conclusion' => $conclusion, 'started_at' => '2026-12-11T08:59:00Z', 'completed_at' => '2026-12-11T09:09:00Z'];

        return ['id' => $id, 'run_id' => $run, 'run_attempt' => 1, 'name' => 'check', 'status' => 'completed', 'conclusion' => $conclusion, 'steps' => [$step]];
    }

    /**
     * @return array<string, string>
     */
    private function branches(): array
    {
        return [
            'repository' => json_encode(['default_branch' => 'main'], JSON_THROW_ON_ERROR),
            'branches' => json_encode([
                ['name' => 'feat/4870-advisory', 'commit' => ['sha' => self::FIX_HEAD], 'protected' => false],
                ['name' => 'main', 'commit' => ['sha' => self::MAIN_HEAD], 'protected' => true],
            ], JSON_THROW_ON_ERROR),
        ];
    }

    private function queueTheFix(string $conclusion): void
    {
        $this->record($conclusion);
        self::bootKernel();
        $container = self::getContainer();
        EmptyDatabase::in($container);
        $manager = $container->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $manager);
        new SchemaTool($manager)->createSchema($manager->getMetadataFactory()->getAllMetadata());
        $this->scriptGitHub();
        $this->heads()->queue(new PushedHead('widget', new ChangeId(self::PULL_4871), new CommitId(self::FIX_HEAD)), $this->clock()->now());
    }

    private function recordTheBuildThatOpened(): void
    {
        $ledger = self::getContainer()->get(Ledger::class);
        self::assertInstanceOf(Ledger::class, $ledger);
        $payload = json_encode(['project' => 'widget', 'task' => '4870', 'run' => 'run-1', 'step' => BuildStep::PullRequest->value, 'outcome' => BuildStepOutcome::Passed->value, 'change' => self::PULL_4871], JSON_THROW_ON_ERROR);
        self::assertTrue($ledger->append(new LedgerEvent(LedgerEventKind::BuildStepEnded, $payload))->succeeded());
    }

    private function look(): LookAtQueuedHead
    {
        $look = self::getContainer()->get('intakt.test.look_at_queued_head');
        self::assertInstanceOf(LookAtQueuedHead::class, $look);

        return $look;
    }

    private function queued(): ReviewLaneHead
    {
        return $this->heads()->queued('widget', new ChangeId(self::PULL_4871)) ?? throw new LogicException('The fix is not queued.');
    }

    private function record(string $conclusion): void
    {
        new Filesystem()->dumpFile($this->recording, json_encode([
            'pulls' => [['number' => 4871, 'head' => ['sha' => self::FIX_HEAD], 'updated_at' => '2026-12-11T09:00:00+00:00']],
            'workflow_runs' => [['name' => 'CI', 'event' => 'pull_request', 'head_sha' => self::FIX_HEAD, 'created_at' => '2026-12-11T09:30:00+00:00', 'status' => 'completed', 'conclusion' => $conclusion]],
        ], JSON_THROW_ON_ERROR));
    }

    // The log reader is rebuilt around a scripted download, because the container gives it a bare client of its own that no test can reach.
    private function scriptGitHub(): void
    {
        $container = self::getContainer();
        $trust = new RecordedTrust($this->clock());
        $github = new MockHttpClient(fn (string $method, string $url, array $options): ResponseInterface => $this->github($method, $url, $options) ?? $trust->answer($url, $options), 'https://api.github.com');
        $container->set('http_client', $github);
        $container->set('github.client', $github);
        $container->set(WatchedRepositories::class, new WatchedRepositories(['widget' => ['github' => 'acme/widget']]));
        $calls = $container->get(GitHubCalls::class);
        $tokens = $container->get(CheckedInstallationTokens::class);
        self::assertInstanceOf(GitHubCalls::class, $calls);
        self::assertInstanceOf(CheckedInstallationTokens::class, $tokens);
        $container->set(GitHubJobLogs::class, new GitHubJobLogs($calls, $tokens, new MockHttpClient(fn (string $method, string $url): MockResponse => $this->answered('log/'.substr($url, strlen(self::LOGS))))));
    }

    private function heads(): ReviewLaneHeads
    {
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $manager);

        return new ReviewLaneHeads($manager);
    }

    private function clock(): ClockInterface
    {
        $clock = self::getContainer()->get(ClockInterface::class);
        self::assertInstanceOf(ClockInterface::class, $clock);

        return $clock;
    }

    /**
     * @param array<mixed> $options
     */
    private function github(string $method, string $url, array $options): ?ResponseInterface
    {
        $address = new Uri($url);
        $path = $address->getPath();
        $repository = '/repos/acme/widget';

        return match (true) {
            str_starts_with($path, '/app/installations/') && !str_ends_with($path, '/access_tokens') => new MockResponse((string) file_get_contents(__DIR__.'/../../../../Plugin/GitHubForge/Fixtures/installation_issues_write.json')),
            1 === preg_match('#^/repos/acme/widget/issues/(\d+)/labels$#', $path, $issue) => $this->labelsAdded($method, (int) $issue[1], is_string($options['body'] ?? null) ? $options['body'] : ''),
            1 === preg_match('#^/repos/acme/widget/actions/jobs/(\d+)/logs$#', $path, $job) => $this->requested('logs/'.$job[1], new MockResponse('', ['http_code' => 302, 'response_headers' => ['Location' => self::LOGS.$job[1]]])),
            1 === preg_match('#^/repos/acme/widget/actions/runs/(\d+)/jobs$#', $path, $run) => $this->requested('jobs/'.$run[1], $this->answered('jobs/'.$run[1])),
            $repository.'/actions/runs' === $path => $this->runsOf((string) $address->getQuery()),
            str_starts_with($path, $repository.'/contents/') => $this->contentsOf(substr($path, strlen($repository) + 1), (string) $address->getQuery()),
            str_starts_with($path, $repository.'/compare/') => $this->requested(substr($path, strlen($repository) + 1), $this->answered(substr($path, strlen($repository) + 1))),
            $repository.'/branches' === $path => $this->requested('branches', $this->answered('branches')),
            $repository === $path => $this->requested('repository', $this->answered('repository')),
            default => null,
        };
    }

    private function labelsAdded(string $method, int $number, string $body): MockResponse
    {
        $this->writes[] = sprintf('%s /repos/acme/widget/issues/%d/labels %s', $method, $number, $body);
        $current = $this->labels[$number] ?? throw new LogicException('No scripted issue #'.$number);
        $added = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
        $names = is_array($added) && is_array($added['labels'] ?? null) ? array_filter($added['labels'], is_string(...)) : [];
        $this->labels[$number] = array_values(array_unique([...$current, ...$names]));

        return new MockResponse(json_encode(array_map(static fn (string $name): array => ['name' => $name], $this->labels[$number]), JSON_THROW_ON_ERROR));
    }

    private function requested(string $request, MockResponse $answer): MockResponse
    {
        $this->requests[] = $request;

        return $answer;
    }

    private function answered(string $key): MockResponse
    {
        return new MockResponse($this->answers[$key] ?? throw new LogicException('No scripted answer for '.$key));
    }

    private function runsOf(string $query): MockResponse
    {
        parse_str($query, $parameters);
        $head = is_string($parameters['head_sha'] ?? null) ? $parameters['head_sha'] : '';

        return $this->requested('runs?head_sha='.$head, $this->answered(self::MAIN_HEAD === $head ? 'runs/'.$head : 'runs?head_sha='.$head));
    }

    // Not found where no blob is scripted, because that is GitHub's answer for a path the commit does not hold.
    private function contentsOf(string $path, string $query): MockResponse
    {
        parse_str($query, $parameters);
        $key = $path.'@'.(is_string($parameters['ref'] ?? null) ? $parameters['ref'] : '');

        return $this->requested($key, array_key_exists($key, $this->answers) ? $this->answered($key) : new MockResponse('{"message":"Not Found"}', ['http_code' => 404]));
    }
}
