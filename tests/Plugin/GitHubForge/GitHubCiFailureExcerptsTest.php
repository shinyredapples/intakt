<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubForge;

use Intakt\Core\Git\Contract\BuildCheckout;
use Intakt\Core\Git\Contract\GitCall;
use Intakt\Core\Git\Contract\HardenedGit;
use Intakt\Core\Platform\Contract\Redaction;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CiFailureExcerpt;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\GitHubForge\Domain\CiDefinition;
use Intakt\Plugin\GitHubForge\Domain\CiFinding;
use Intakt\Plugin\GitHubForge\Domain\CiScan;
use Intakt\Plugin\GitHubForge\Domain\CiScanResult;
use Intakt\Plugin\GitHubForge\Domain\CiWorkflows;
use Intakt\Plugin\GitHubForge\Domain\CommitNotRead;
use Intakt\Plugin\GitHubForge\Domain\ContainedTrigger;
use Intakt\Plugin\GitHubForge\Domain\ExpectedInstallation;
use Intakt\Plugin\GitHubForge\Domain\FailedStepExcerpt;
use Intakt\Plugin\GitHubForge\Domain\HostedRunnerLabel;
use Intakt\Plugin\GitHubForge\Domain\SecretReferences;
use Intakt\Plugin\GitHubForge\Domain\TokenPermissions;
use Intakt\Plugin\GitHubForge\Domain\WorkflowBlockValue;
use Intakt\Plugin\GitHubForge\Domain\WorkflowEntry;
use Intakt\Plugin\GitHubForge\Domain\WorkflowFile;
use Intakt\Plugin\GitHubForge\Domain\WorkflowFileScan;
use Intakt\Plugin\GitHubForge\Domain\WorkflowFinding;
use Intakt\Plugin\GitHubForge\Domain\WorkflowFormNotRead;
use Intakt\Plugin\GitHubForge\Domain\WorkflowInlineValue;
use Intakt\Plugin\GitHubForge\Domain\WorkflowLine;
use Intakt\Plugin\GitHubForge\Domain\WorkflowMapping;
use Intakt\Plugin\GitHubForge\Domain\WorkflowReader;
use Intakt\Plugin\GitHubForge\Domain\WorkflowRisk;
use Intakt\Plugin\GitHubForge\Domain\WorkflowScalar;
use Intakt\Plugin\GitHubForge\Domain\WorkflowSequence;
use Intakt\Plugin\GitHubForge\Domain\WorkflowSide;
use Intakt\Plugin\GitHubForge\Infrastructure\AppJwt;
use Intakt\Plugin\GitHubForge\Infrastructure\CheckedInstallationTokens;
use Intakt\Plugin\GitHubForge\Infrastructure\CiLogExcerpt;
use Intakt\Plugin\GitHubForge\Infrastructure\FailedRun;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubCalls;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubCiFailureExcerpts;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubFailedJobs;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubJobLogs;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubMoments;
use Intakt\Plugin\GitHubForge\Infrastructure\InstallationReadBack;
use Intakt\Plugin\GitHubForge\Infrastructure\InstallationReader;
use Intakt\Plugin\GitHubForge\Infrastructure\InstallationTokenMinter;
use Intakt\Plugin\GitHubForge\Infrastructure\InstallationTokens;
use Intakt\Plugin\GitHubForge\Infrastructure\IssueRead;
use Intakt\Plugin\GitHubForge\Infrastructure\LogMoment;
use Intakt\Plugin\GitHubForge\Infrastructure\MainWorkflowHistory;
use Intakt\Plugin\GitHubForge\Infrastructure\MirrorWorkflows;
use Intakt\Plugin\GitHubForge\Infrastructure\NextLinks;
use Intakt\Plugin\GitHubForge\Infrastructure\PartIssueCalls;
use Intakt\Plugin\GitHubForge\Infrastructure\PullRequestAddress;
use Intakt\Plugin\GitHubForge\Infrastructure\PullRequestBase;
use Intakt\Plugin\GitHubForge\Infrastructure\RepositoryAddress;
use Intakt\Plugin\GitHubForge\Infrastructure\StartSecond;
use Intakt\Plugin\GitHubForge\Infrastructure\StepLineSelection;
use Intakt\Plugin\GitHubForge\Infrastructure\WatchedRepositories;
use Intakt\Tests\Core\Git\TemporaryRepository;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\ResponseInterface;

// Over a git repository the test builds and GitHub answers written in the format of its API (the job and its log are the fixtures of CiLogExcerptTest), because no real CI run can be read here.
#[CoversClass(GitHubCiFailureExcerpts::class)]
#[CoversClass(GitHubJobLogs::class)]
#[CoversClass(GitHubFailedJobs::class)]
#[CoversClass(GitHubCalls::class)]
#[CoversClass(FailedRun::class)]
#[UsesClass(PullRequestBase::class)]
#[UsesClass(CiFailureExcerpt::class)]
#[UsesClass(CiLogExcerpt::class)]
#[UsesClass(FailedStepExcerpt::class)]
#[UsesClass(LogMoment::class)]
#[UsesClass(StartSecond::class)]
#[UsesClass(StepLineSelection::class)]
#[UsesClass(Redaction::class)]
#[UsesClass(PartIssueCalls::class)]
#[UsesClass(IssueRead::class)]
#[UsesClass(NextLinks::class)]
#[UsesClass(GitHubMoments::class)]
#[UsesClass(PullRequestAddress::class)]
#[UsesClass(RepositoryAddress::class)]
#[UsesClass(WatchedRepositories::class)]
#[UsesClass(CheckedInstallationTokens::class)]
#[UsesClass(InstallationTokens::class)]
#[UsesClass(MirrorWorkflows::class)]
#[UsesClass(MainWorkflowHistory::class)]
#[UsesClass(HardenedGit::class)]
#[UsesClass(GitCall::class)]
#[UsesClass(CiScan::class)]
#[UsesClass(CiScanResult::class)]
#[UsesClass(CiWorkflows::class)]
#[UsesClass(CiFinding::class)]
#[UsesClass(CiDefinition::class)]
#[UsesClass(CommitNotRead::class)]
#[UsesClass(WorkflowFile::class)]
#[UsesClass(WorkflowFileScan::class)]
#[UsesClass(WorkflowReader::class)]
#[UsesClass(WorkflowInlineValue::class)]
#[UsesClass(WorkflowBlockValue::class)]
#[UsesClass(TokenPermissions::class)]
#[UsesClass(SecretReferences::class)]
#[UsesClass(WorkflowLine::class)]
#[UsesClass(WorkflowEntry::class)]
#[UsesClass(WorkflowMapping::class)]
#[UsesClass(WorkflowScalar::class)]
#[UsesClass(WorkflowSequence::class)]
#[UsesClass(WorkflowFinding::class)]
#[UsesClass(WorkflowFormNotRead::class)]
#[UsesClass(WorkflowRisk::class)]
#[UsesClass(WorkflowSide::class)]
#[UsesClass(HostedRunnerLabel::class)]
#[UsesClass(ContainedTrigger::class)]
final class GitHubCiFailureExcerptsTest extends TestCase
{
    private const string PULL = 'https://github.com/acme/widget/pull/7';
    private const string CI = '.github/workflows/ci.yml';
    private const string CLEAN = "name: checks\non:\n  pull_request:\npermissions:\n  contents: read\njobs:\n  check:\n    runs-on: ubuntu-24.04\n    steps:\n      - run: bin/check\n";
    private const string SELF_HOSTED = "name: deploy\non: push\npermissions:\n  contents: read\njobs:\n  deploy:\n    runs-on: self-hosted\n    steps:\n      - run: bin/deploy\n";
    private const string STORAGE = 'https://results.example.com/logs/';
    private const string RUNS = 'GET /repos/acme/widget/actions/runs';
    private const string JOBS = 'GET /repos/acme/widget/actions/runs/511/jobs';

    private TemporaryRepository $repository;

    private string $head;

    /** @var list<string> */
    private array $requests = [];

    /** @var list<string> */
    private array $tokenSentTo = [];

    private string $log = '';

    /** @var list<array<mixed>> */
    private array $jobs = [];

    private int $jobAttempt = 1;

    private string $location = self::STORAGE;

    private int $downloadStatus = 200;

    private mixed $downloadBuffer = null;

    // Null for main as the mirror holds it, the base a run merged with when nothing moved since.
    private ?string $runBase = null;

    public function testAHeadWhoseThreeWorkflowSidesScanCleanGetsItsFailedStepWithTheTokenItPrintedRedacted(): void
    {
        $this->log = str_replace('Failed asserting that 1 is identical to 2.', 'Failed asserting that 1 is identical to 2 with '.$this->token(), $this->log);

        self::assertSame(implode("\n", [
            'Failed step: Run tests',
            'There was 1 failure:',
            '',
            '1) Widget\Tests\SumTest::testAddsTwoNumbers',
            'Failed asserting that 1 is identical to 2 with [redacted]',
            '',
            'tests/SumTest.php:14',
            '##[error]Process completed with exit code 1.',
        ]), $this->excerpt()?->text);
        self::assertSame([self::RUNS, self::JOBS, 'GET /repos/acme/widget/actions/jobs/9001/logs', 'GET results.example.com/logs/9001'], $this->requests);
    }

    public function testTheLogDownloadFromTheStorageHostCarriesNoInstallationToken(): void
    {
        self::assertNotNull($this->excerpt());
        self::assertSame([self::RUNS, self::JOBS, 'GET /repos/acme/widget/actions/jobs/9001/logs'], $this->tokenSentTo);
    }

    // Streamed and dropped, so the downloaded log is not also kept in the client's temporary buffer.
    public function testTheLogDownloadIsNotBufferedByTheClient(): void
    {
        self::assertNotNull($this->excerpt());
        self::assertFalse($this->downloadBuffer);
    }

    public function testARiskyWorkflowOnTheHeadGivesNoExcerptAndAsksGitHubNothing(): void
    {
        $this->head = $this->repository->commitFile('.github/workflows/deploy.yml', self::SELF_HOSTED);

        self::assertNull($this->excerpt());
        self::assertSame([], $this->requests);
    }

    public function testARiskyWorkflowOnMainGivesNoExcerptAndAsksGitHubNothing(): void
    {
        $this->repository->checkout('main');
        $this->repository->commitFile('.github/workflows/deploy.yml', self::SELF_HOSTED);

        self::assertNull($this->excerpt());
        self::assertSame([], $this->requests);
    }

    public function testAMergedWorkflowThatCannotBeReadGivesNoExcerptThoughTheHeadAndMainEachScanClean(): void
    {
        // Two hunks far apart merge without a conflict, and each adds its own top-level env, so only the merged file holds the key twice.
        $this->head = $this->repository->commitFile(self::CI, str_replace("name: checks\n", "name: checks\nenv:\n  FIRST: one\n", self::CLEAN));
        $this->repository->checkout('main');
        $this->repository->commitFile(self::CI, self::CLEAN."env:\n  SECOND: two\n");

        self::assertNull($this->excerpt());
        self::assertSame([], $this->requests);
        self::assertSame([WorkflowSide::Merged], array_values(array_unique(array_map(static fn (CiFinding $finding): WorkflowSide => $finding->side, $this->scanOfTheHead()->findings), SORT_REGULAR)));
    }

    // The run merged the head with main while main held the self-hosted workflow, so all three sides scanning clean now says nothing about its runner.
    public function testASelfHostedWorkflowMainAddedAndRemovedSinceTheHeadBranchedGivesNoExcerptThoughAllThreeSidesScanClean(): void
    {
        $this->repository->checkout('main');
        $this->repository->commitFile('.github/workflows/deploy.yml', self::SELF_HOSTED);
        $this->repository->removeFile('.github/workflows/deploy.yml');

        self::assertNull($this->excerpt());
        self::assertSame([], $this->requests);
        self::assertSame([], $this->scanOfTheHead()->findings);
    }

    public function testAMainThatChangedOnlyOtherFilesSinceTheHeadBranchedStillGivesTheExcerpt(): void
    {
        $this->repository->checkout('main');
        $this->repository->commitFile('src/Other.php', "<?php\n");

        self::assertNotNull($this->excerpt());
    }

    // A base the mirror lacks, because main can gain a self-hosted workflow on GitHub after the fetch and a run merge the head with it while the mirror still scans clean.
    public function testARunThatMergedTheHeadWithAMainTheMirrorHasNotFetchedGivesNoExcerptAndReadsNoJob(): void
    {
        $this->runBase = str_repeat('f', 40);

        self::assertNull($this->excerpt());
        self::assertSame([self::RUNS], $this->requests);
    }

    public function testARunThatNamesNoBaseGivesNoExcerptAndReadsNoJob(): void
    {
        $this->runBase = '';

        self::assertNull($this->excerpt());
        self::assertSame([self::RUNS], $this->requests);
    }

    public function testARunBaseInCapitalLettersIsTheSameCommit(): void
    {
        $this->runBase = strtoupper($this->repository->objectAt('main'));

        self::assertNotNull($this->excerpt());
    }

    public function testARunThatMergedTheHeadWithAMainBeforeTheHeadBranchedGivesNoExcerpt(): void
    {
        $this->runBase = $this->repository->objectAt('main');
        $this->repository->checkout('main');
        $this->repository->commitFile('src/Main.php', "<?php\n");
        $this->repository->checkout('head');
        $this->head = $this->repository->merge('main');

        self::assertNull($this->excerpt());
    }

    public function testARunThatMergedTheHeadWithAnEarlierMainWhoseWorkflowsHeldStillGivesTheExcerpt(): void
    {
        $this->runBase = $this->repository->objectAt('main');
        $this->repository->checkout('main');
        $this->repository->commitFile('src/Other.php', "<?php\n");

        self::assertNotNull($this->excerpt());
    }

    public function testAHeadMissingFromTheMirrorFailsTheScanAndGivesNoExcerpt(): void
    {
        $this->head = str_repeat('e', 40);

        self::assertNull($this->excerpt());
        self::assertSame([], $this->requests);
    }

    public function testARerunStartedBetweenTheRunAndTheJobListingGivesNoExcerptAndReadsNoLog(): void
    {
        $this->jobAttempt = 2;

        self::assertNull($this->excerpt());
        self::assertSame([self::RUNS, self::JOBS], $this->requests);
    }

    public function testAFailedLogDownloadGivesNoExcerpt(): void
    {
        $this->downloadStatus = 500;

        self::assertNull($this->excerpt());
    }

    public function testALogAddressThatIsNotHttpsIsNeverDownloaded(): void
    {
        $this->location = 'http://results.example.com/logs/';

        self::assertNull($this->excerpt());
        self::assertSame([self::RUNS, self::JOBS, 'GET /repos/acme/widget/actions/jobs/9001/logs'], $this->requests);
    }

    public function testAJobWithoutAFailedStepCostsNoLogDownload(): void
    {
        $job = $this->failedJob(9001);
        $job['steps'] = [['name' => 'Set up job', 'status' => 'completed', 'conclusion' => 'success', 'number' => 1, 'started_at' => '2026-12-01T10:00:00Z', 'completed_at' => '2026-12-01T10:00:01Z']];
        $this->jobs = [$job];

        self::assertNull($this->excerpt());
        self::assertSame([self::RUNS, self::JOBS], $this->requests);
    }

    public function testOnlyTheFirstThreeFailedJobsHaveTheirLogsRead(): void
    {
        $this->jobs = [$this->failedJob(9001), $this->failedJob(9002), $this->failedJob(9003), $this->failedJob(9004)];

        self::assertSame(GitHubCiFailureExcerpts::MAX_JOBS, substr_count((string) $this->excerpt()?->text, 'Failed step: Run tests'));
        self::assertNotContains('GET /repos/acme/widget/actions/jobs/9004/logs', $this->requests);
    }

    public function testALogLineAtTheLineLimitIsRead(): void
    {
        $this->log = str_repeat('x', GitHubJobLogs::MAX_LINE_BYTES)."\n".$this->log;

        self::assertNotNull($this->excerpt());
    }

    public function testALogLineOverTheLineLimitGivesNoExcerpt(): void
    {
        $this->log = str_repeat('x', GitHubJobLogs::MAX_LINE_BYTES + 1)."\n".$this->log;

        self::assertNull($this->excerpt());
    }

    public function testALogAtTheSizeLimitIsRead(): void
    {
        $this->log = $this->filler(GitHubJobLogs::MAX_BYTES - strlen($this->log)).$this->log;

        self::assertNotNull($this->excerpt());
    }

    public function testALogOverTheSizeLimitGivesNoExcerpt(): void
    {
        $this->log = $this->filler(GitHubJobLogs::MAX_BYTES - strlen($this->log) + 1).$this->log;

        self::assertNull($this->excerpt());
    }

    protected function setUp(): void
    {
        $this->repository = new TemporaryRepository();
        $this->repository->commitFile(self::CI, self::CLEAN);
        $this->repository->checkoutNewBranch('head');
        $this->head = $this->repository->commitFile('src/Sum.php', "<?php\n");
        $this->log = $this->fixture('ci_failed_job.log');
        $this->jobs = [$this->failedJob(9001)];
    }

    protected function tearDown(): void
    {
        $this->repository->remove();
    }

    private function token(): string
    {
        // Put together here, because a token-shaped literal in the repository is what the secret scan refuses.
        return 'ghp_'.str_repeat('A1b2', 9);
    }

    private function excerpt(): ?CiFailureExcerpt
    {
        $this->repository->checkout('main');

        return $this->excerpts()->excerptOf('widget', new ChangeId(self::PULL), new CommitId($this->head));
    }

    private function excerpts(): GitHubCiFailureExcerpts
    {
        $clock = new MockClock('2026-12-01 10:30:00 UTC');
        $identity = new RecordedInstallation($clock, 'installation-secret')->client();
        $jwt = new AppJwt('12345', AppKey::generate()->private, $clock);
        $tokens = new InstallationTokens(new InstallationTokenMinter($jwt, $identity, new NullLogger()), '678', $clock);
        $expected = ExpectedInstallation::fromSettings('contents:write,pull_requests:write,workflows:write', 'acme/widget,acme/gadget');
        $readings = FreshReadings::at($clock);
        $readBack = new InstallationReadBack(new InstallationReader($jwt, $tokens, new GitHubCalls($identity, $readings, $tokens)), $expected, new NullLogger());
        $calls = new GitHubCalls(new MockHttpClient($this->answer(...), 'https://api.github.com'), $readings, $tokens);
        $checkedTokens = new CheckedInstallationTokens($readBack, $tokens);
        $repositories = new WatchedRepositories(['widget' => ['github' => 'acme/widget']]);
        $checkout = self::createStub(BuildCheckout::class);
        $checkout->method('mirrorOf')->willReturn($this->repository->path.'/.git');

        return new GitHubCiFailureExcerpts(
            $checkout,
            new MirrorWorkflows(new HardenedGit()),
            new MainWorkflowHistory(new HardenedGit()),
            $this->scan(),
            new GitHubFailedJobs(new PartIssueCalls($calls, $checkedTokens, new NextLinks()), $repositories, new GitHubMoments()),
            new GitHubJobLogs($calls, $checkedTokens, $repositories),
            new CiLogExcerpt(new GitHubMoments()),
            new Redaction(),
            new NullLogger(),
        );
    }

    /**
     * @param array<string, mixed> $options
     */
    private function answer(string $method, string $url, array $options): ResponseInterface
    {
        $path = (string) parse_url($url, PHP_URL_PATH);
        $host = (string) parse_url($url, PHP_URL_HOST);
        $request = $method.' '.('api.github.com' === $host ? '' : $host).$path;
        $this->requests[] = $request;
        $headers = $options['normalized_headers'] ?? [];
        if (is_array($headers) && isset($headers['authorization'])) {
            $this->tokenSentTo[] = $request;
        }

        if (str_starts_with($url, self::STORAGE)) {
            $this->downloadBuffer = $options['buffer'] ?? null;
        }

        return match (true) {
            str_starts_with($url, self::STORAGE) => new MockResponse($this->log, ['http_code' => $this->downloadStatus]),
            1 === preg_match('#/actions/jobs/(\d+)/logs$#', $path, $job) => new MockResponse('', ['http_code' => 302, 'response_headers' => ['Location' => $this->location.$job[1]]]),
            str_ends_with($path, '/actions/runs/511/jobs') => new MockResponse($this->listing('jobs', $this->jobs)),
            str_ends_with($path, '/actions/runs') => new MockResponse($this->listing('workflow_runs', [$this->failedRun()])),
            default => throw new LogicException('No recorded answer for '.$url),
        };
    }

    /**
     * @param list<array<mixed>> $entries
     */
    private function listing(string $key, array $entries): string
    {
        $entries = array_map(fn (array $entry): array => 'jobs' === $key ? [...$entry, 'run_attempt' => $this->jobAttempt] : $entry, $entries);

        return json_encode(['total_count' => count($entries), $key => $entries], JSON_THROW_ON_ERROR);
    }

    /**
     * @return array<string, mixed>
     */
    private function failedRun(): array
    {
        $base = $this->runBase ?? $this->repository->objectAt('main');
        $pull = ['number' => 7, ...('' === $base ? [] : ['base' => ['ref' => 'main', 'sha' => $base]])];

        return ['id' => 511, 'workflow_id' => 10, 'run_number' => 4, 'run_attempt' => 1, 'event' => 'pull_request', 'head_sha' => $this->head, 'status' => 'completed', 'conclusion' => 'failure', 'created_at' => '2026-12-01T09:59:58Z', 'pull_requests' => [$pull]];
    }

    private function scan(): CiScan
    {
        $reader = new WorkflowReader(new WorkflowInlineValue(), new WorkflowBlockValue());

        return new CiScan(new WorkflowFileScan($reader, new TokenPermissions(), new SecretReferences()), new CiDefinition($reader));
    }

    private function scanOfTheHead(): CiScanResult
    {
        return $this->scan()->of(new MirrorWorkflows(new HardenedGit())->of($this->repository->path.'/.git', $this->head));
    }

    /**
     * @return array<mixed>
     */
    private function failedJob(int $id): array
    {
        $job = json_decode($this->fixture('ci_failed_job.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($job);

        return [...$job, 'id' => $id, 'run_id' => 511, 'run_attempt' => $this->jobAttempt];
    }

    // Lines without a moment, so the excerpt passes over them while the download still counts their bytes.
    private function filler(int $bytes): string
    {
        $line = str_repeat('x', GitHubJobLogs::MAX_LINE_BYTES - 1)."\n";
        $whole = intdiv($bytes, strlen($line));
        $rest = $bytes - $whole * strlen($line);

        return str_repeat($line, $whole).(0 === $rest ? '' : str_repeat('x', $rest - 1)."\n");
    }

    private function fixture(string $name): string
    {
        $content = file_get_contents(__DIR__.'/Fixtures/'.$name);

        return false === $content ? throw new LogicException('Missing fixture '.$name) : $content;
    }
}
