<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubForge;

use Intakt\Core\Git\Contract\BuildCheckout;
use Intakt\Core\Git\Contract\HardenedGit;
use Intakt\Core\Platform\Contract\Redaction;
use Intakt\Core\Platform\Contract\Redactor;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CiFeedback;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\GitHubForge\Domain\CiDefinition;
use Intakt\Plugin\GitHubForge\Domain\CiLogExcerpt;
use Intakt\Plugin\GitHubForge\Domain\CiScan;
use Intakt\Plugin\GitHubForge\Domain\ExpectedInstallation;
use Intakt\Plugin\GitHubForge\Domain\FailedJob;
use Intakt\Plugin\GitHubForge\Domain\FailedStep;
use Intakt\Plugin\GitHubForge\Domain\RunRevision;
use Intakt\Plugin\GitHubForge\Domain\SecretReferences;
use Intakt\Plugin\GitHubForge\Domain\TokenPermissions;
use Intakt\Plugin\GitHubForge\Domain\WorkflowBlockValue;
use Intakt\Plugin\GitHubForge\Domain\WorkflowFileScan;
use Intakt\Plugin\GitHubForge\Domain\WorkflowInlineValue;
use Intakt\Plugin\GitHubForge\Domain\WorkflowReader;
use Intakt\Plugin\GitHubForge\Infrastructure\AppJwt;
use Intakt\Plugin\GitHubForge\Infrastructure\CheckedInstallationTokens;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubCalls;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubFailedCiFeedback;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubFailedJobs;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubMoments;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubRunRevisions;
use Intakt\Plugin\GitHubForge\Infrastructure\InstallationReadBack;
use Intakt\Plugin\GitHubForge\Infrastructure\InstallationReader;
use Intakt\Plugin\GitHubForge\Infrastructure\InstallationTokenMinter;
use Intakt\Plugin\GitHubForge\Infrastructure\InstallationTokens;
use Intakt\Plugin\GitHubForge\Infrastructure\MirrorWorkflows;
use Intakt\Plugin\GitHubForge\Infrastructure\SecretScan;
use Intakt\Plugin\GitHubForge\Infrastructure\WatchedRepositories;
use Intakt\Plugin\GitHubForge\Infrastructure\WorkflowClearance;
use Intakt\Tests\Core\Git\TemporaryRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\ResponseInterface;

#[CoversClass(GitHubFailedCiFeedback::class)]
#[CoversClass(GitHubFailedJobs::class)]
#[CoversClass(WorkflowClearance::class)]
#[CoversClass(FailedJob::class)]
#[CoversClass(FailedStep::class)]
#[CoversClass(RunRevision::class)]
#[CoversClass(GitHubRunRevisions::class)]
#[UsesClass(CiFeedback::class)]
#[UsesClass(GitHubMoments::class)]
#[UsesClass(CiLogExcerpt::class)]
#[UsesClass(CiScan::class)]
#[UsesClass(MirrorWorkflows::class)]
#[UsesClass(HardenedGit::class)]
#[UsesClass(GitHubCalls::class)]
#[UsesClass(SecretScan::class)]
#[UsesClass(Redaction::class)]
final class GitHubFailedCiFeedbackTest extends TestCase
{
    private const string CLEAN = "on: push\npermissions: read-all\njobs:\n  check:\n    runs-on: ubuntu-24.04\n    steps:\n      - run: ./scripts/test.sh\n";
    private const string SELF_HOSTED = "on: push\npermissions: read-all\njobs:\n  check:\n    runs-on: self-hosted\n    steps:\n      - run: ./scripts/test.sh\n";
    private const string PULL = 'https://github.com/acme/widgets/pull/7';
    private const string STEP_LINE = '2026-12-06T10:00:02.0000000Z ';

    private TemporaryRepository $repository;
    private string $main;
    private string $head;

    private string $log = "2026-12-06T10:00:01.1234567Z \e[32mStarting the tests\e[0m\n2026-12-06T10:00:02.0000000Z ##[error]Process completed with exit code 1.\n2026-12-06T10:00:09.0000000Z ##[error]Post job cleanup failed.\n";
    private int $logStatus = 200;

    /** @var list<string> */
    private array $requested = [];

    public function testARedHeadWhoseWorkflowsTheScanClearsGetsTheCleanedExcerptOfItsFailedJob(): void
    {
        $this->headWith(self::CLEAN);

        $feedback = $this->feedback();

        self::assertSame([1, "Failed job \"check\", step \"Run tests\":\n##[error]Process completed with exit code 1."], [$feedback->failedJobs, $feedback->excerpt]);
    }

    public function testAHeadWhoseOwnWorkflowRunsOnASelfHostedRunnerGetsOnlyTheNumberOfFailedJobsAndNoLogIsRead(): void
    {
        $this->headWith(self::SELF_HOSTED);

        $feedback = $this->feedback();

        self::assertSame([null, 'CI failed with 1 failed job; the log is withheld, because the workflow scan did not clear every job of this change.'], [$feedback->excerpt, $feedback->text()]);
        self::assertSame([], array_values(array_filter($this->requested, static fn (string $url): bool => str_ends_with($url, '/logs'))));
    }

    public function testMainsRiskyWorkflowWithholdsTheLogToo(): void
    {
        $this->repository->commitFile('.github/workflows/ci.yml', self::SELF_HOSTED);
        $this->repository->checkoutNewBranch('head');
        $this->head = $this->repository->commitFile('scripts/test.sh', "test\n");
        $this->repository->checkout('main');

        self::assertNull($this->feedback()->excerpt);
    }

    public function testAnUnreadableWorkflowFailsClosed(): void
    {
        $this->repository->checkoutNewBranch('head');
        symlink('ci.yml', $this->repository->path.'/.github/workflows/linked.yml');
        $this->head = $this->repository->commitFile('scripts/test.sh', "test\n");
        $this->repository->checkout('main');

        self::assertSame([1, null], [$this->feedback()->failedJobs, $this->feedback()->excerpt]);
    }

    public function testAScanThatCannotReadTheHeadFailsClosed(): void
    {
        $this->headWith(self::CLEAN);
        $this->head = str_repeat('e', 40);

        self::assertSame([1, null], [$this->feedback()->failedJobs, $this->feedback()->excerpt]);
    }

    public function testALogThatCannotBeReadGivesTheOneLine(): void
    {
        $this->headWith(self::CLEAN);
        $this->logStatus = 404;

        self::assertSame([1, null], [$this->feedback()->failedJobs, $this->feedback()->excerpt]);
    }

    public function testACredentialInTheLogIsRedactedAndALineThatStillHoldsOneIsDropped(): void
    {
        $this->headWith(self::CLEAN);
        // Built at run time, so the repository holds no credential-shaped text.
        $shape = 'ghp_'.str_repeat('Ab3', 12);
        $unredacted = 'npm_'.str_repeat('aB3dE', 7).'x';
        $this->log = self::STEP_LINE."error: the push used {$shape}\n".self::STEP_LINE."error: the install used {$unredacted}\n".self::STEP_LINE."error: the tests failed\n";

        $excerpt = (string) $this->feedback()->excerpt;

        self::assertSame([true, false, false, true], [str_contains($excerpt, 'error: the push used [redacted]'), str_contains($excerpt, $shape), str_contains($excerpt, 'the install used'), str_contains($excerpt, 'error: the tests failed')]);
    }

    public function testACredentialThatStraddlesTheLineLimitIsRedactedWholeBeforeTheLineIsCut(): void
    {
        $this->headWith(self::CLEAN);
        // Built at run time, so the repository holds no credential-shaped text.
        $shape = 'ghp_'.str_repeat('Ab3', 12);
        $this->log = self::STEP_LINE.'error: '.str_repeat('x', CiLogExcerpt::MAX_LINE_CHARACTERS - 7 - 31).' '.$shape.' '.str_repeat('y', 50)."\n";

        $excerpt = (string) $this->feedback()->excerpt;

        self::assertSame([false, CiLogExcerpt::MAX_LINE_CHARACTERS], [str_contains($excerpt, 'ghp_'), mb_strlen(explode("\n", $excerpt)[1])]);
    }

    public function testALogThatNamesAPrivateKeyGivesTheOneLine(): void
    {
        $this->headWith(self::CLEAN);
        // Built at run time, so the repository holds no key-shaped text; the header is in another step than the body, so no line-by-line redaction could find it.
        $header = sprintf('-----BEGIN %s PRIVATE KEY%s', 'RSA', '-----');
        $this->log = "2026-12-06T10:00:00Z {$header}\n".self::STEP_LINE.str_repeat('Ab3', 21)."\n".self::STEP_LINE."error: the tests failed\n";

        self::assertSame([1, null], [$this->feedback()->failedJobs, $this->feedback()->excerpt]);
    }

    public function testARunOfAnotherPullRequestOfTheSameHeadWithholdsTheLog(): void
    {
        $this->headWith(self::CLEAN);

        $feedback = $this->feedbackWith([['id' => 10, 'workflow_id' => 1, 'event' => 'pull_request', 'head_sha' => $this->head, 'status' => 'completed', 'conclusion' => 'failure', 'pull_requests' => [['number' => 83, 'base' => ['sha' => $this->main]]]]]);

        self::assertSame([1, null], [$feedback->failedJobs, $feedback->excerpt]);
    }

    public function testARunThatNamesThisAndAnotherPullRequestOnAnotherBaseWithholdsTheLog(): void
    {
        $this->headWith(self::CLEAN);

        $feedback = $this->feedbackWith([['id' => 10, 'workflow_id' => 1, 'event' => 'pull_request', 'head_sha' => $this->head, 'status' => 'completed', 'conclusion' => 'failure', 'pull_requests' => [['number' => 7, 'base' => ['sha' => $this->main]], ['number' => 83, 'base' => ['sha' => str_repeat('b', 40)]]]]]);

        self::assertSame([1, null], [$feedback->failedJobs, $feedback->excerpt]);
    }

    public function testARunThatNamesThisAndAnotherPullRequestOnTheSameBaseGetsTheExcerpt(): void
    {
        $this->headWith(self::CLEAN);

        $feedback = $this->feedbackWith([['id' => 10, 'workflow_id' => 1, 'event' => 'pull_request', 'head_sha' => $this->head, 'status' => 'completed', 'conclusion' => 'failure', 'pull_requests' => [['number' => 7, 'base' => ['sha' => $this->main]], ['number' => 83, 'base' => ['sha' => $this->main]]]]]);

        self::assertNotNull($feedback->excerpt);
    }

    public function testANewerPassedRunOfAnotherPullRequestOfTheSameHeadLeavesThisPullRequestsFailure(): void
    {
        $this->headWith(self::CLEAN);
        $run = ['workflow_id' => 1, 'event' => 'pull_request', 'head_sha' => $this->head, 'status' => 'completed'];

        $feedback = $this->feedbackWith([
            $run + ['id' => 10, 'conclusion' => 'failure', 'pull_requests' => [['number' => 7, 'base' => ['sha' => $this->main]]]],
            $run + ['id' => 11, 'conclusion' => 'success', 'pull_requests' => [['number' => 83, 'base' => ['sha' => $this->main]]]],
        ]);

        self::assertSame(1, $feedback->failedJobs);
    }

    public function testANewerPassedRunThatAlsoNamesAnotherPullRequestReplacesThisPullRequestsFailure(): void
    {
        $this->headWith(self::CLEAN);
        $run = ['workflow_id' => 1, 'event' => 'pull_request', 'head_sha' => $this->head, 'status' => 'completed'];
        $pull = ['number' => 7, 'base' => ['sha' => $this->main]];

        $feedback = $this->feedbackWith([
            $run + ['id' => 10, 'conclusion' => 'failure', 'pull_requests' => [$pull]],
            $run + ['id' => 11, 'conclusion' => 'success', 'pull_requests' => [$pull, ['number' => 83, 'base' => ['sha' => $this->main]]]],
        ]);

        self::assertSame(0, $feedback->failedJobs);
    }

    public function testARunOfThisPullRequestIsClearedAgainstTheBaseItRanOn(): void
    {
        $risky = $this->repository->commitFile('.github/workflows/ci.yml', self::SELF_HOSTED);
        $this->main = $this->repository->commitFile('.github/workflows/ci.yml', self::CLEAN);
        $this->repository->checkoutNewBranch('head');
        $this->head = $this->repository->commitFile('scripts/test.sh', "test\n");
        $this->repository->checkout('main');

        self::assertSame(
            [null, 'Failed job "check", step "Run tests":'."\n".'##[error]Process completed with exit code 1.'],
            [$this->pullRequestRunOn($risky)->excerpt, $this->pullRequestRunOn($this->main)->excerpt],
        );
    }

    public function testAPassedRerunOfTheFailedWorkflowLeavesNoFailedJob(): void
    {
        $this->headWith(self::CLEAN);
        $this->requested = [];

        $feedback = $this->feedbackWith([['id' => 10, 'workflow_id' => 1, 'event' => 'push', 'head_sha' => $this->head, 'status' => 'completed', 'conclusion' => 'failure'], ['id' => 12, 'workflow_id' => 1, 'event' => 'push', 'head_sha' => $this->head, 'status' => 'completed', 'conclusion' => 'success']]);

        self::assertSame([0, null], [$feedback->failedJobs, $feedback->excerpt]);
    }

    public function testAFailedListingOfTheRunsFailsTheRead(): void
    {
        $this->headWith(self::CLEAN);

        $this->expectException(ForgeReadFailed::class);

        $this->feedbackWith(null);
    }

    public function testALogLongerThanTheLimitIsCutAtTheLimit(): void
    {
        $this->headWith(self::CLEAN);
        $this->log = str_repeat("x\n", GitHubFailedJobs::LOG_BYTES);

        self::assertSame(GitHubFailedJobs::LOG_BYTES, strlen($this->jobs()->logOf('alpha', new FailedJob(100, 'check', null, RunRevision::pushed()))));
    }

    public function testACredentialThatTheLogLimitCutsLeavesNoFragmentInTheExcerpt(): void
    {
        $this->headWith(self::CLEAN);
        // Built at run time, so the repository holds no credential-shaped text.
        $line = self::STEP_LINE.'error: the install used npm_'.str_repeat('aB3dE', 7).'x';
        // Eleven bytes into the credential, because such a fragment is too short for any redaction pattern to recognise.
        $this->log = str_repeat("x\n", intdiv(GitHubFailedJobs::LOG_BYTES - strlen($line) + 25, 2)).$line."\n";

        self::assertStringNotContainsString('npm_', (string) $this->feedback()->excerpt);
    }

    public function testALogCutAtTheLimitEndsAtItsLastWholeLine(): void
    {
        $this->headWith(self::CLEAN);
        $this->log = str_repeat("x\n", intdiv(GitHubFailedJobs::LOG_BYTES, 2) - 1).'yz'.str_repeat('w', 10)."\n";

        self::assertSame("x\n", substr($this->jobs()->logOf('alpha', new FailedJob(100, 'check', null, RunRevision::pushed())), -2));
    }

    protected function setUp(): void
    {
        $this->repository = new TemporaryRepository();
        $this->main = $this->repository->commitFile('.github/workflows/ci.yml', self::CLEAN);
    }

    protected function tearDown(): void
    {
        $this->repository->remove();
    }

    private function headWith(string $workflow): void
    {
        $this->repository->checkoutNewBranch('head');
        $this->head = $this->repository->commitFile('.github/workflows/ci.yml', $workflow);
        $this->repository->checkout('main');
    }

    private function feedback(): CiFeedback
    {
        return $this->feedbackWith([['id' => 10, 'workflow_id' => 1, 'event' => 'push', 'head_sha' => $this->head, 'status' => 'completed', 'conclusion' => 'failure'], ['id' => 11, 'workflow_id' => 2, 'event' => 'push', 'head_sha' => $this->head, 'status' => 'completed', 'conclusion' => 'success']]);
    }

    private function pullRequestRunOn(string $base): CiFeedback
    {
        return $this->feedbackWith([['id' => 10, 'workflow_id' => 1, 'event' => 'pull_request', 'head_sha' => $this->head, 'status' => 'completed', 'conclusion' => 'failure', 'pull_requests' => [['number' => 7, 'base' => ['sha' => $base]]]]]);
    }

    /**
     * @param list<array<string, mixed>>|null $runs
     */
    private function feedbackWith(?array $runs): CiFeedback
    {
        $checkouts = self::createStub(BuildCheckout::class);
        $checkouts->method('mirrorOf')->willReturn($this->repository->path.'/.git');
        $reader = new WorkflowReader(new WorkflowInlineValue(), new WorkflowBlockValue());
        $clearance = new WorkflowClearance($checkouts, new MirrorWorkflows(new HardenedGit()), new CiScan(new WorkflowFileScan($reader, new TokenPermissions(), new SecretReferences()), new CiDefinition($reader)), new NullLogger());
        $redactor = new class implements Redactor {
            public function redact(string $text): string
            {
                return new Redaction()->redact($text);
            }
        };

        return new GitHubFailedCiFeedback($this->jobs($runs), $clearance, new CiLogExcerpt(), $redactor, new SecretScan(dirname(__DIR__, 3), 'gitleaks'), new NullLogger())->of('alpha', new ChangeId(self::PULL), new CommitId($this->head));
    }

    /**
     * @param list<array<string, mixed>>|null $runs
     */
    private function jobs(?array $runs = []): GitHubFailedJobs
    {
        $http = new MockHttpClient(function (string $method, string $url) use ($runs): ResponseInterface {
            $this->requested[] = $url;

            return $this->answer((string) parse_url($url, PHP_URL_PATH), $runs);
        }, 'https://api.github.com');
        $clock = new MockClock('2026-12-06 10:00:00 UTC');
        $identity = new RecordedInstallation($clock, 'installation-secret')->client();
        $jwt = new AppJwt('12345', AppKey::generate()->private, $clock);
        $tokens = new InstallationTokens(new InstallationTokenMinter($jwt, $identity, new NullLogger()), '678', $clock);
        $expected = ExpectedInstallation::fromSettings('contents:write,pull_requests:write,workflows:write', 'acme/widget,acme/gadget');
        $readings = FreshReadings::at($clock);
        $readBack = new InstallationReadBack(new InstallationReader($jwt, $tokens, new GitHubCalls($identity, $readings, $tokens)), $expected, new NullLogger());

        return new GitHubFailedJobs(new GitHubCalls($http, $readings, $tokens), new CheckedInstallationTokens($readBack, $tokens), new WatchedRepositories(['alpha' => ['github' => 'acme/widgets']]), new GitHubMoments(), new GitHubRunRevisions());
    }

    /**
     * @param list<array<string, mixed>>|null $runs
     */
    private function answer(string $path, ?array $runs): ResponseInterface
    {
        return match ($path) {
            '/repos/acme/widgets/actions/runs' => null === $runs ? new MockResponse('{}', ['http_code' => 502]) : $this->json(['total_count' => count($runs), 'workflow_runs' => $runs]),
            '/repos/acme/widgets/actions/runs/10/jobs' => $this->json(['total_count' => 2, 'jobs' => [
                ['id' => 100, 'name' => 'check', 'status' => 'completed', 'conclusion' => 'failure', 'steps' => [['name' => 'Set up', 'conclusion' => 'success'], ['name' => 'Run tests', 'conclusion' => 'failure', 'started_at' => '2026-12-06T10:00:01Z', 'completed_at' => '2026-12-06T10:00:02Z']]],
                ['id' => 101, 'name' => 'lint', 'status' => 'completed', 'conclusion' => 'success', 'steps' => []],
            ]]),
            '/repos/acme/widgets/actions/jobs/100/logs' => new MockResponse($this->log, ['http_code' => $this->logStatus]),
            default => new MockResponse('{}', ['http_code' => 404]),
        };
    }

    /**
     * @param array<mixed> $answer
     */
    private function json(array $answer): MockResponse
    {
        return new MockResponse(json_encode($answer, JSON_THROW_ON_ERROR), ['http_code' => 200]);
    }
}
