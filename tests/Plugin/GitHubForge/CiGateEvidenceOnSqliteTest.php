<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubForge;

use DateTimeImmutable;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ChangeNotFound;
use Intakt\Plugin\Forge\Contract\CiGateEvidence;
use Intakt\Plugin\Forge\Contract\CiRun;
use Intakt\Plugin\Forge\Contract\CiRunOrigin;
use Intakt\Plugin\Forge\Contract\CiRunState;
use Intakt\Plugin\Forge\Contract\CiState;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\FailedCiGate;
use Intakt\Plugin\Forge\Contract\ForgeBranch;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\TestedBase;
use Intakt\Plugin\GitHubForge\Infrastructure\CheckedInstallationTokens;
use Intakt\Plugin\GitHubForge\Infrastructure\CheckSummary;
use Intakt\Plugin\GitHubForge\Infrastructure\GateStepPlace;
use Intakt\Plugin\GitHubForge\Infrastructure\GateStepReading;
use Intakt\Plugin\GitHubForge\Infrastructure\GateStepWindow;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubCalls;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubCiGateEvidence;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubCiJobs;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubCiRuns;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubGateSteps;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubJobLogs;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubMoments;
use Intakt\Plugin\GitHubForge\Infrastructure\LogMoment;
use Intakt\Plugin\GitHubForge\Infrastructure\LogStamps;
use Intakt\Plugin\GitHubForge\Infrastructure\PartIssueCalls;
use Intakt\Plugin\GitHubForge\Infrastructure\PullRequestAddress;
use Intakt\Plugin\GitHubForge\Infrastructure\RepositoryAddress;
use Intakt\Plugin\GitHubForge\Infrastructure\RunBaseOfPullRequest;
use Intakt\Plugin\GitHubForge\Infrastructure\WatchedRepositories;
use Intakt\Tests\Support\KernelTestCase;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Uri\Rfc3986\Uri;

// The read as the SQLite test install wires it, with GitHub scripted in the shape of the advisory case (#4870 the issue, #4871 and #4872 its pull requests), so exact-head attribution is proven through the container.
#[CoversClass(GitHubCiGateEvidence::class)]
#[CoversClass(GitHubGateSteps::class)]
#[CoversClass(GitHubCiJobs::class)]
#[CoversClass(CheckSummary::class)]
#[CoversClass(FailedCiGate::class)]
#[UsesClass(GitHubJobLogs::class)]
#[UsesClass(PartIssueCalls::class)]
#[UsesClass(GitHubCalls::class)]
#[UsesClass(GitHubMoments::class)]
#[UsesClass(GateStepWindow::class)]
#[UsesClass(GateStepReading::class)]
#[UsesClass(GateStepPlace::class)]
#[UsesClass(LogMoment::class)]
#[UsesClass(LogStamps::class)]
#[UsesClass(PullRequestAddress::class)]
#[UsesClass(RepositoryAddress::class)]
#[UsesClass(WatchedRepositories::class)]
#[UsesClass(CiRunOrigin::class)]
#[UsesClass(TestedBase::class)]
#[UsesClass(GitHubCiRuns::class)]
#[UsesClass(CiState::class)]
#[UsesClass(CiRun::class)]
#[CoversClass(RunBaseOfPullRequest::class)]
final class CiGateEvidenceOnSqliteTest extends KernelTestCase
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
    private const string SHARED_HEAD = '4871cccccccccccccccccccccccccccccccccccc';
    private const string PULL_4871 = 'https://github.com/acme/widget/pull/4871';
    private const string PULL_4872 = 'https://github.com/acme/widget/pull/4872';
    private const string WORKFLOW = '10';
    private const string LOGS = 'https://logs.example.test/job/';
    private const string GATE_STEP_START = '2026-12-11T08:59:00Z';
    private const string GATE_STEP_END = '2026-12-11T09:09:00Z';
    private const string MAIN_RUNS = 'runs?head_sha='.self::MAIN_HEAD.'&branch=main&per_page=100';
    private const string CANDIDATE_RUNS = 'runs?head_sha='.self::SHARED_HEAD.'&per_page=100';

    /** @var array<string, string> */
    private array $answers = [];

    /** @var list<string> */
    private array $requests = [];

    /** @var array<string, mixed> */
    private array $savedServer = [];

    /** @var array<string, mixed> */
    private array $savedEnv = [];

    public function testTheAuditGateFailingOnMainsPinnedHeadIsNamedWithThatHeadAndItsPushOrigin(): void
    {
        $this->answers = [
            'runs/'.self::MAIN_HEAD => $this->listing('workflow_runs', [
                $this->workflowRun(801, self::OLDER_MAIN_HEAD, 'failure'),
                $this->workflowRun(802, self::MAIN_HEAD, 'failure'),
            ]),
            'jobs/802' => $this->listing('jobs', [$this->job(9802, 802, 'failure'), $this->job(9803, 802, 'success')]),
            'log/9802' => $this->fixture('audit_failed.log'),
        ];

        $evidence = $this->evidence()->failedGatesOnBranch('widget', $this->main(self::MAIN_HEAD));

        self::assertEquals([new FailedCiGate('audit', new CommitId(self::MAIN_HEAD), new CiRunOrigin(self::WORKFLOW, 'push', null), self::gateStepEnd())], $evidence);
        self::assertSame([self::MAIN_RUNS, 'jobs/802', 'logs/9802'], $this->requests);
    }

    public function testTheNightlyAndAManualRunFailingOnMainsPinnedHeadAreNamedWithTheirOwnOrigins(): void
    {
        $this->answers = [
            'runs/'.self::MAIN_HEAD => $this->listing('workflow_runs', [
                $this->workflowRun(861, self::MAIN_HEAD, 'success'),
                [...$this->workflowRun(862, self::MAIN_HEAD, 'failure'), 'event' => 'schedule'],
                [...$this->workflowRun(863, self::MAIN_HEAD, 'failure'), 'event' => 'workflow_dispatch'],
            ]),
            'jobs/862' => $this->listing('jobs', [$this->job(9862, 862, 'failure')]),
            'jobs/863' => $this->listing('jobs', [$this->job(9863, 863, 'failure')]),
            'log/9862' => $this->fixture('audit_failed.log'),
            'log/9863' => $this->summaryLog('{"result":"fail","failed":["audit","tests"]}'),
        ];

        self::assertEquals([
            new FailedCiGate('audit', new CommitId(self::MAIN_HEAD), new CiRunOrigin(self::WORKFLOW, 'schedule', null), self::gateStepEnd()),
            new FailedCiGate('audit', new CommitId(self::MAIN_HEAD), new CiRunOrigin(self::WORKFLOW, 'workflow_dispatch', null), self::gateStepEnd()),
            new FailedCiGate('tests', new CommitId(self::MAIN_HEAD), new CiRunOrigin(self::WORKFLOW, 'workflow_dispatch', null), self::gateStepEnd()),
        ], $this->evidence()->failedGatesOnBranch('widget', $this->main(self::MAIN_HEAD)));
    }

    public function testAFailedJobWhoseGateStepDidNotFailNamesNoGateAndItsLogIsNotRead(): void
    {
        $this->answers = [
            'runs/'.self::MAIN_HEAD => $this->listing('workflow_runs', [$this->workflowRun(871, self::MAIN_HEAD, 'failure')]),
            'jobs/871' => $this->listing('jobs', [[...$this->job(9871, 871, 'failure'), 'steps' => [
                ['name' => 'Time the gates', 'number' => 9, 'status' => 'completed', 'conclusion' => 'failure'],
                ['name' => 'Run the gates', 'number' => 10, 'status' => 'completed', 'conclusion' => 'skipped'],
            ]]]),
        ];

        self::assertSame([], $this->evidence()->failedGatesOnBranch('widget', $this->main(self::MAIN_HEAD)));
        self::assertSame([self::MAIN_RUNS, 'jobs/871'], $this->requests);
    }

    public function testAFailedJobListedWithoutItsStepsFailsTheRead(): void
    {
        $job = $this->job(9881, 881, 'failure');
        unset($job['steps']);
        $this->answers = [
            'runs/'.self::MAIN_HEAD => $this->listing('workflow_runs', [$this->workflowRun(881, self::MAIN_HEAD, 'failure')]),
            'jobs/881' => $this->listing('jobs', [$job]),
        ];

        $this->expectExceptionObject(new ForgeReadFailed('GitHub listed the job 9881 without its steps.'));

        (void) $this->evidence()->failedGatesOnBranch('widget', $this->main(self::MAIN_HEAD));
    }

    public function testARunOfAnotherBranchOrOfAPullRequestOnMainsHeadIsNoEvidenceForMain(): void
    {
        $this->answers = ['runs/'.self::MAIN_HEAD => $this->listing('workflow_runs', [
            [...$this->workflowRun(811, self::MAIN_HEAD, 'failure'), 'head_branch' => 'feat/advisory'],
            [...$this->workflowRun(812, self::MAIN_HEAD, 'failure'), ...$this->ofPullRequest(4871)],
        ])];

        self::assertSame([], $this->evidence()->failedGatesOnBranch('widget', $this->main(self::MAIN_HEAD)));
        self::assertSame([self::MAIN_RUNS], $this->requests);
    }

    public function testAProjectOffGitHubHasNoFailedGateOnItsMainAndNothingIsRead(): void
    {
        self::assertSame([], $this->evidence()->failedGatesOnBranch('local', $this->main(self::MAIN_HEAD)));
        self::assertSame([], $this->requests);
    }

    public function testAGateFailingOnlyOnOnePullRequestsHeadStaysWithThatChangeAndNeverReachesMainOrTheOtherChange(): void
    {
        $this->answers = [
            'runs/'.self::MAIN_HEAD => $this->listing('workflow_runs', [$this->workflowRun(821, self::MAIN_HEAD, 'success')]),
            'runs/'.self::SHARED_HEAD => $this->listing('workflow_runs', [
                [...$this->workflowRun(822, self::SHARED_HEAD, 'failure'), ...$this->ofPullRequest(4871), 'head_branch' => 'fix/advisory'],
                [...$this->workflowRun(823, self::SHARED_HEAD, 'success'), ...$this->ofPullRequest(4872), 'head_branch' => 'fix/advisory'],
            ]),
            'jobs/822' => $this->listing('jobs', [$this->job(9822, 822, 'failure')]),
            'log/9822' => $this->summaryLog('{"result":"fail","failed":["tests"],"report":"var/check/report.md"}'),
        ];
        $evidence = $this->evidence();

        self::assertEquals([
            'main' => [],
            '#4871' => [new FailedCiGate('tests', new CommitId(self::SHARED_HEAD), new CiRunOrigin(self::WORKFLOW, 'pull_request', new ChangeId(self::PULL_4871)), self::gateStepEnd())],
            '#4872' => [],
        ], [
            'main' => $evidence->failedGatesOnBranch('widget', $this->main(self::MAIN_HEAD)),
            '#4871' => $evidence->failedGatesOfChange('widget', new ChangeId(self::PULL_4871), new CommitId(self::SHARED_HEAD)),
            '#4872' => $evidence->failedGatesOfChange('widget', new ChangeId(self::PULL_4872), new CommitId(self::SHARED_HEAD)),
        ]);
    }

    public function testAPullRequestsFailedGateNamesTheBaseItsOwnEntryOnTheRunLists(): void
    {
        $this->answers = [
            'runs/'.self::SHARED_HEAD => $this->listing('workflow_runs', [[...$this->candidateRun(822, 'failure'), 'pull_requests' => [
                ['number' => 4872, 'base' => ['ref' => 'main', 'sha' => self::OLDER_MAIN_HEAD]],
                ['number' => 4871, 'base' => ['ref' => 'main', 'sha' => self::OLDER_MAIN_HEAD]],
            ]]]),
            'jobs/822' => $this->listing('jobs', [$this->job(9822, 822, 'failure')]),
            'log/9822' => $this->summaryLog('{"result":"fail","failed":["audit"],"report":"var/check/report.md"}'),
        ];

        $evidence = $this->evidence()->failedGatesOfChange('widget', new ChangeId(self::PULL_4871), new CommitId(self::SHARED_HEAD));

        self::assertEquals([new TestedBase('main', new CommitId(self::OLDER_MAIN_HEAD))], array_map(static fn (FailedCiGate $failed): ?TestedBase => $failed->base, $evidence));
    }

    public function testARunListingPullRequestsOnDifferentBasesNamesNoTestedBase(): void
    {
        $this->answers = [
            'runs/'.self::SHARED_HEAD => $this->listing('workflow_runs', [[...$this->candidateRun(822, 'failure'), 'pull_requests' => [
                ['number' => 4872, 'base' => ['ref' => 'maintenance', 'sha' => self::MAIN_HEAD]],
                ['number' => 4871, 'base' => ['ref' => 'main', 'sha' => self::OLDER_MAIN_HEAD]],
            ]]]),
            'jobs/822' => $this->listing('jobs', [$this->job(9822, 822, 'failure')]),
            'log/9822' => $this->summaryLog('{"result":"fail","failed":["audit"],"report":"var/check/report.md"}'),
        ];

        $evidence = $this->evidence()->failedGatesOfChange('widget', new ChangeId(self::PULL_4871), new CommitId(self::SHARED_HEAD));

        self::assertSame([null], array_map(static fn (FailedCiGate $failed): ?TestedBase => $failed->base, $evidence));
    }

    public function testAPullRequestsBaseWithoutAFullCommitHashFailsTheRead(): void
    {
        $this->answers = [
            'runs/'.self::SHARED_HEAD => $this->listing('workflow_runs', [[...$this->candidateRun(822, 'failure'), 'pull_requests' => [['number' => 4871, 'base' => ['ref' => 'main', 'sha' => 'abc']]]]]),
            'jobs/822' => $this->listing('jobs', [$this->job(9822, 822, 'failure')]),
            'log/9822' => $this->summaryLog('{"result":"fail","failed":["audit"],"report":"var/check/report.md"}'),
        ];

        $this->expectExceptionObject(new ForgeReadFailed('GitHub listed the base of pull request 4871 on a run without its branch or commit.'));

        (void) $this->evidence()->failedGatesOfChange('widget', new ChangeId(self::PULL_4871), new CommitId(self::SHARED_HEAD));
    }

    public function testAPullRequestsGateFailingInAnotherWorkflowIsNoEvidenceAndItsJobsAreNotRead(): void
    {
        $this->answers = ['runs/'.self::SHARED_HEAD => $this->listing('workflow_runs', [[...$this->candidateRun(822, 'failure'), 'workflow_id' => 11, 'path' => '.github/workflows/experimental.yml']])];

        self::assertSame([], $this->evidence()->failedGatesOfChange('widget', new ChangeId(self::PULL_4871), new CommitId(self::SHARED_HEAD)));
        self::assertSame([self::CANDIDATE_RUNS], $this->requests);
    }

    public function testANewerPassingRunReplacesAnOlderFailureOfTheSameOriginListedBeforeIt(): void
    {
        $this->answers = ['runs/'.self::MAIN_HEAD => $this->listing('workflow_runs', [
            $this->workflowRun(831, self::MAIN_HEAD, 'failure'),
            [...$this->workflowRun(832, self::MAIN_HEAD, 'success'), 'run_number' => 32, 'created_at' => '2026-12-11T09:30:00Z'],
        ])];

        self::assertSame([], $this->evidence()->failedGatesOnBranch('widget', $this->main(self::MAIN_HEAD)));
    }

    public function testARerunStartedBetweenListingTheRunsAndItsJobsSuppliesNoEvidenceForTheEarlierAttempt(): void
    {
        $this->answers = [
            'runs/'.self::MAIN_HEAD => $this->listing('workflow_runs', [$this->workflowRun(841, self::MAIN_HEAD, 'failure')]),
            'jobs/841' => $this->listing('jobs', [[...$this->job(9841, 841, 'failure'), 'run_attempt' => 2, 'status' => 'queued', 'conclusion' => null]]),
        ];

        $this->expectExceptionObject(new ForgeReadFailed('GitHub listed a job of another attempt than 1 for run 841.'));

        (void) $this->evidence()->failedGatesOnBranch('widget', $this->main(self::MAIN_HEAD));
    }

    public function testAFailedJobWhoseLogHoldsNoGateSummaryNamesNoGate(): void
    {
        $this->answers = $this->failedMainRunLogging("2026-12-11T09:00:01.0000000Z ##[error]No time left for the gates.\n");

        self::assertSame([], $this->evidence()->failedGatesOnBranch('widget', $this->main(self::MAIN_HEAD)));
    }

    public function testASummaryPrintedBeforeThePassingSummaryOfTheGatesNamesNoGate(): void
    {
        $this->answers = $this->failedMainRunLogging($this->summaryLog('{"result":"fail","failed":["audit"]}', '{"result":"pass","failed":[]}'));

        self::assertSame([], $this->evidence()->failedGatesOnBranch('widget', $this->main(self::MAIN_HEAD)));
    }

    public function testACleanupStepFailingAfterTheGateStepLeavesTheFailedGateNamed(): void
    {
        $this->answers = $this->failedMainRunLogging($this->summaryLog('{"result":"fail","failed":["audit"]}')
            ."2026-12-11T09:09:02.0000000Z ##[group]Run cid=\"\$(cat \"\$RUNNER_TEMP/gates.cid\" 2> /dev/null)\" || exit 0\n"
            ."2026-12-11T09:09:02.0010000Z ##[endgroup]\n"
            ."2026-12-11T09:09:03.0000000Z ##[error]Process completed with exit code 1.\n");

        self::assertEquals([new FailedCiGate('audit', new CommitId(self::MAIN_HEAD), new CiRunOrigin(self::WORKFLOW, 'push', null), self::gateStepEnd())], $this->evidence()->failedGatesOnBranch('widget', $this->main(self::MAIN_HEAD)));
    }

    public function testAFailedGateStepListedWithoutItsCompletionFailsTheRead(): void
    {
        $job = $this->job(9891, 891, 'failure');
        $job['steps'] = [['name' => 'Run the gates', 'number' => 12, 'status' => 'completed', 'conclusion' => 'failure']];
        $this->answers = [
            'runs/'.self::MAIN_HEAD => $this->listing('workflow_runs', [$this->workflowRun(891, self::MAIN_HEAD, 'failure')]),
            'jobs/891' => $this->listing('jobs', [$job]),
        ];

        $this->expectExceptionObject(new ForgeReadFailed('GitHub listed the failed gate step of job 9891 without its start or completion.'));

        (void) $this->evidence()->failedGatesOnBranch('widget', $this->main(self::MAIN_HEAD));
    }

    public function testAFailedGateStepListedWithoutItsStartFailsTheRead(): void
    {
        $job = $this->job(9891, 891, 'failure');
        $job['steps'] = [['name' => 'Run the gates', 'number' => 12, 'status' => 'completed', 'conclusion' => 'failure', 'completed_at' => self::GATE_STEP_END]];
        $this->answers = [
            'runs/'.self::MAIN_HEAD => $this->listing('workflow_runs', [$this->workflowRun(891, self::MAIN_HEAD, 'failure')]),
            'jobs/891' => $this->listing('jobs', [$job]),
        ];

        $this->expectExceptionObject(new ForgeReadFailed('GitHub listed the failed gate step of job 9891 without its start or completion.'));

        (void) $this->evidence()->failedGatesOnBranch('widget', $this->main(self::MAIN_HEAD));
    }

    public function testASummaryThatIsNotJsonFailsTheRead(): void
    {
        $this->answers = $this->failedMainRunLogging($this->summaryLog('{"result":"fail","failed":["audit"'));

        $this->expectExceptionObject(new ForgeReadFailed('GitHub logged a gate summary that is not JSON.'));

        (void) $this->evidence()->failedGatesOnBranch('widget', $this->main(self::MAIN_HEAD));
    }

    public function testASummaryNamingSomethingOtherThanAGateFailsTheRead(): void
    {
        $this->answers = $this->failedMainRunLogging($this->summaryLog('{"result":"fail","failed":["audit; rm -rf"]}'));

        $this->expectExceptionObject(new ForgeReadFailed('GitHub logged a gate summary without a list of gate names.'));

        (void) $this->evidence()->failedGatesOnBranch('widget', $this->main(self::MAIN_HEAD));
    }

    public function testAFailedSummaryWithoutAFailedGateFailsTheRead(): void
    {
        $this->answers = $this->failedMainRunLogging($this->summaryLog('{"result":"fail","failed":[]}'));

        $this->expectExceptionObject(new ForgeReadFailed('GitHub logged a gate summary whose result does not match its failed gates.'));

        (void) $this->evidence()->failedGatesOnBranch('widget', $this->main(self::MAIN_HEAD));
    }

    public function testAPullRequestOfAnotherRepositoryIsNotFoundWithoutARead(): void
    {
        $change = new ChangeId('https://github.com/acme/gadget/pull/4871');

        try {
            (void) $this->evidence()->failedGatesOfChange('widget', $change, new CommitId(self::SHARED_HEAD));
            self::fail('The pull request is not in the project\'s repository.');
        } catch (ChangeNotFound) {
            self::assertSame([], $this->requests);
        }
    }

    public function testTheCandidatesGateStepThatPassedInTheCiWorkflowIsAPassEvenWhenALaterStepFailed(): void
    {
        $this->answers = [
            'runs/'.self::SHARED_HEAD => $this->listing('workflow_runs', [$this->candidateRun(901, 'failure')]),
            'jobs/901' => $this->listing('jobs', [[...$this->job(9901, 901, 'failure'), 'steps' => [
                $this->gateStep('success'),
                ['name' => 'Stop the gates', 'number' => 13, 'status' => 'completed', 'conclusion' => 'failure'],
            ]]]),
        ];

        self::assertEquals(self::gateStepStart(), $this->evidence()->gatePassStartedAt('widget', new ChangeId(self::PULL_4871), new CommitId(self::SHARED_HEAD)));
        self::assertSame([self::CANDIDATE_RUNS, 'jobs/901'], $this->requests);
    }

    // A re-run of one part lists the others with their first times, so the latest start would make an old pass look new.
    public function testAPassSpreadOverSeveralJobsStartedWithTheEarliestOfThem(): void
    {
        $this->serveJobsOfRun(901, [
            [...$this->job(9902, 901, 'success'), 'steps' => [[...$this->gateStep('success'), 'started_at' => '2026-12-11T09:31:00Z']]],
            [...$this->job(9901, 901, 'success'), 'name' => 'static'],
            [...$this->job(9904, 901, 'success'), 'name' => 'gate-tests', 'steps' => [[...$this->gateStep('success'), 'started_at' => '2026-12-11T09:32:00Z']]],
            [...$this->job(9903, 901, 'skipped'), 'name' => 'nightly-failed', 'steps' => []],
        ]);

        self::assertEquals(self::gateStepStart(), $this->evidence()->gatePassStartedAt('widget', new ChangeId(self::PULL_4871), new CommitId(self::SHARED_HEAD)));
    }

    /**
     * @param array<string, mixed> $other
     */
    #[DataProvider('jobsThatDidNotPassTheirGates')]
    public function testAPassedGateStepIsNoPassWhileAnotherJobsGatesAreNotKnownToHavePassed(array $other): void
    {
        $jobs = [];
        foreach (GitHubGateSteps::JOBS as $place => $name) {
            $jobs[] = [...$this->job(9901 + $place, 901, 'success'), 'name' => $name, ...($name === ($other['name'] ?? 'gate-tests') ? $other : [])];
        }
        $this->serveJobsOfRun(901, $jobs);

        self::assertNull($this->evidence()->gatePassStartedAt('widget', new ChangeId(self::PULL_4871), new CommitId(self::SHARED_HEAD)));
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function jobsThatDidNotPassTheirGates(): iterable
    {
        $step = static fn (?string $conclusion): array => ['name' => 'Run the gates', 'number' => 12, 'status' => null === $conclusion ? 'in_progress' : 'completed', 'conclusion' => $conclusion, 'started_at' => self::GATE_STEP_START, 'completed_at' => null];

        $setUp = ['name' => 'Set up job', 'number' => 1, 'status' => 'completed', 'conclusion' => 'failure'];

        yield 'failed' => [['conclusion' => 'failure', 'steps' => [$step('failure')]]];
        yield 'stopped before the gates' => [['conclusion' => 'failure', 'steps' => [$step('skipped')]]];
        yield 'cancelled during the gates' => [['conclusion' => 'cancelled', 'steps' => [$step('cancelled')]]];
        yield 'failed while the first part was set up' => [['name' => 'check', 'conclusion' => 'failure', 'steps' => [$setUp]]];
        yield 'failed while another part was set up' => [['name' => 'static', 'conclusion' => 'failure', 'steps' => [$setUp]]];
        yield 'cancelled while the last part was set up' => [['name' => 'gate-tests', 'conclusion' => 'cancelled', 'steps' => [$setUp]]];
        yield 'cancelled before it started' => [['conclusion' => 'cancelled', 'steps' => []]];
        yield 'waiting for a runner' => [['status' => 'queued', 'conclusion' => null, 'steps' => []]];
        yield 'running, with the gate step not listed yet' => [['status' => 'in_progress', 'conclusion' => null, 'steps' => [['name' => 'Set up job', 'number' => 1, 'status' => 'completed', 'conclusion' => 'success']]]];
        yield 'running its gates' => [['status' => 'in_progress', 'conclusion' => null, 'steps' => [$step(null)]]];
    }

    public function testTwoPassedPartsAreNoPassWhenTheThirdIsNotListed(): void
    {
        $this->serveJobsOfRun(901, [$this->job(9901, 901, 'success'), [...$this->job(9902, 901, 'success'), 'name' => 'static']]);

        self::assertNull($this->evidence()->gatePassStartedAt('widget', new ChangeId(self::PULL_4871), new CommitId(self::SHARED_HEAD)));
    }

    #[DataProvider('placesOfASkippedPart')]
    public function testThreePartsPassOnlyWhenNoneOfThemWasSkipped(?int $skipped): void
    {
        $jobs = [];
        foreach (GitHubGateSteps::JOBS as $place => $name) {
            $jobs[] = [...$this->job(9901 + $place, 901, 'success'), 'name' => $name, ...($place === $skipped ? ['conclusion' => 'skipped', 'steps' => []] : [])];
        }
        $this->serveJobsOfRun(901, $jobs);

        self::assertEquals(null === $skipped ? self::gateStepStart() : null, $this->evidence()->gatePassStartedAt('widget', new ChangeId(self::PULL_4871), new CommitId(self::SHARED_HEAD)));
    }

    /**
     * @return iterable<string, array{?int}>
     */
    public static function placesOfASkippedPart(): iterable
    {
        yield 'none' => [null];
        yield 'the first' => [0];
        yield 'the second' => [1];
        yield 'the third' => [2];
    }

    public function testAFailedJobThatRunsNoGatesTakesNothingFromThePass(): void
    {
        $this->serveJobsOfRun(901, [
            $this->job(9901, 901, 'success'),
            [...$this->job(9902, 901, 'failure'), 'name' => 'journeys', 'steps' => [['name' => 'Set up job', 'number' => 1, 'status' => 'completed', 'conclusion' => 'failure']]],
        ]);

        self::assertEquals(self::gateStepStart(), $this->evidence()->gatePassStartedAt('widget', new ChangeId(self::PULL_4871), new CommitId(self::SHARED_HEAD)));
    }

    public function testPassesOnTwoEventsAnswerTheLaterStart(): void
    {
        $this->answers = [
            'runs/'.self::SHARED_HEAD => $this->listing('workflow_runs', [
                $this->candidateRun(991, 'success'),
                [...$this->candidateRun(992, 'success'), 'event' => 'pull_request_target', 'run_number' => 192, 'created_at' => '2026-12-11T09:30:00Z'],
            ]),
            'jobs/991' => $this->listing('jobs', [$this->job(9991, 991, 'success')]),
            'jobs/992' => $this->listing('jobs', [[...$this->job(9992, 992, 'success'), 'steps' => [[...$this->gateStep('success'), 'started_at' => '2026-12-11T09:31:00.000Z']]]]),
        ];

        self::assertEquals(new DateTimeImmutable('2026-12-11T09:31:00Z'), $this->evidence()->gatePassStartedAt('widget', new ChangeId(self::PULL_4871), new CommitId(self::SHARED_HEAD)));
    }

    public function testAPassedGateStepListedWithoutItsStartFailsThePassRead(): void
    {
        $step = $this->gateStep('success');
        unset($step['started_at']);
        $this->answers = [
            'runs/'.self::SHARED_HEAD => $this->listing('workflow_runs', [$this->candidateRun(994, 'success')]),
            'jobs/994' => $this->listing('jobs', [[...$this->job(9994, 994, 'success'), 'steps' => [$step]]]),
        ];

        $this->expectExceptionObject(new ForgeReadFailed('GitHub listed a passed gate step without its start.'));

        (void) $this->evidence()->gatePassStartedAt('widget', new ChangeId(self::PULL_4871), new CommitId(self::SHARED_HEAD));
    }

    public function testAGateFailingInTwoJobsOfARunIsNamedOnceWithTheLaterCompletion(): void
    {
        $this->answers = [
            'runs/'.self::MAIN_HEAD => $this->listing('workflow_runs', [$this->workflowRun(895, self::MAIN_HEAD, 'failure')]),
            'jobs/895' => $this->listing('jobs', [
                [...$this->job(9896, 895, 'failure'), 'steps' => [[...$this->gateStep('failure'), 'completed_at' => '2026-12-11T09:12:00Z']]],
                $this->job(9895, 895, 'failure'),
            ]),
            'log/9895' => $this->fixture('audit_failed.log'),
            'log/9896' => $this->fixture('audit_failed.log'),
        ];

        self::assertEquals(
            [new FailedCiGate('audit', new CommitId(self::MAIN_HEAD), new CiRunOrigin(self::WORKFLOW, 'push', null), new DateTimeImmutable('2026-12-11T09:12:00Z'))],
            $this->evidence()->failedGatesOnBranch('widget', $this->main(self::MAIN_HEAD)),
        );
    }

    public function testASameNamedGateStepThatPassedInAnotherWorkflowIsNoPassAndItsJobsAreNotRead(): void
    {
        $this->answers = [
            'runs/'.self::SHARED_HEAD => $this->listing('workflow_runs', [[...$this->candidateRun(911, 'success'), 'workflow_id' => 11, 'path' => '.github/workflows/gates.yml']]),
            'jobs/911' => $this->listing('jobs', [$this->job(9911, 911, 'success')]),
        ];

        self::assertNull($this->evidence()->gatePassStartedAt('widget', new ChangeId(self::PULL_4871), new CommitId(self::SHARED_HEAD)));
        self::assertSame([self::CANDIDATE_RUNS], $this->requests);
    }

    public function testAPassOnAnotherHeadOrForAnotherPullRequestIsNoPassForTheCandidate(): void
    {
        $this->answers = [
            'runs/'.self::SHARED_HEAD => $this->listing('workflow_runs', [
                [...$this->candidateRun(921, 'success'), 'head_sha' => self::MAIN_HEAD],
                [...$this->candidateRun(922, 'success'), ...$this->ofPullRequest(4872)],
            ]),
            'jobs/921' => $this->listing('jobs', [$this->job(9921, 921, 'success')]),
            'jobs/922' => $this->listing('jobs', [$this->job(9922, 922, 'success')]),
        ];

        self::assertNull($this->evidence()->gatePassStartedAt('widget', new ChangeId(self::PULL_4871), new CommitId(self::SHARED_HEAD)));
        self::assertSame([self::CANDIDATE_RUNS], $this->requests);
    }

    public function testANewerRunWhoseGateStepWasSkippedSupersedesAnOlderPassListedBeforeIt(): void
    {
        $this->answers = [
            'runs/'.self::SHARED_HEAD => $this->listing('workflow_runs', [
                $this->candidateRun(931, 'success'),
                [...$this->candidateRun(932, 'failure'), 'run_number' => 132, 'created_at' => '2026-12-11T09:30:00Z'],
            ]),
            'jobs/931' => $this->listing('jobs', [$this->job(9931, 931, 'success')]),
            'jobs/932' => $this->listing('jobs', [[...$this->job(9932, 932, 'failure'), 'steps' => [$this->gateStep('skipped')]]]),
        ];

        self::assertNull($this->evidence()->gatePassStartedAt('widget', new ChangeId(self::PULL_4871), new CommitId(self::SHARED_HEAD)));
        self::assertSame([self::CANDIDATE_RUNS, 'jobs/932'], $this->requests);
    }

    public function testAnOlderPassOnOneEventStaysAPassWhenANewerRunOnAnotherEventFailedItsGateStep(): void
    {
        $this->answers = [
            'runs/'.self::SHARED_HEAD => $this->listing('workflow_runs', [
                [...$this->candidateRun(982, 'failure'), 'event' => 'pull_request_target', 'run_number' => 182, 'created_at' => '2026-12-11T09:30:00Z'],
                $this->candidateRun(981, 'success'),
            ]),
            'jobs/982' => $this->listing('jobs', [$this->job(9982, 982, 'failure')]),
            'jobs/981' => $this->listing('jobs', [$this->job(9981, 981, 'success')]),
        ];

        self::assertEquals(self::gateStepStart(), $this->evidence()->gatePassStartedAt('widget', new ChangeId(self::PULL_4871), new CommitId(self::SHARED_HEAD)));
        self::assertSame([self::CANDIDATE_RUNS, 'jobs/982', 'jobs/981'], $this->requests);
    }

    public function testAGateStepStillRunningIsNoPass(): void
    {
        $this->answers = [
            'runs/'.self::SHARED_HEAD => $this->listing('workflow_runs', [[...$this->candidateRun(941, 'success'), 'status' => 'in_progress', 'conclusion' => null]]),
            'jobs/941' => $this->listing('jobs', [[...$this->job(9941, 941, 'success'), 'steps' => [[...$this->gateStep('success'), 'status' => 'in_progress']]]]),
        ];

        self::assertNull($this->evidence()->gatePassStartedAt('widget', new ChangeId(self::PULL_4871), new CommitId(self::SHARED_HEAD)));
    }

    public function testARerunStartedBetweenListingTheRunsAndItsJobsSuppliesNoPassForTheListedAttempt(): void
    {
        $this->answers = [
            'runs/'.self::SHARED_HEAD => $this->listing('workflow_runs', [$this->candidateRun(951, 'success')]),
            'jobs/951' => $this->listing('jobs', [[...$this->job(9951, 951, 'success'), 'run_attempt' => 2]]),
        ];

        $this->expectExceptionObject(new ForgeReadFailed('GitHub listed a job of another attempt than 1 for run 951.'));

        (void) $this->evidence()->gatePassStartedAt('widget', new ChangeId(self::PULL_4871), new CommitId(self::SHARED_HEAD));
    }

    public function testARunListedWithoutItsWorkflowPathFailsThePassRead(): void
    {
        $run = $this->candidateRun(961, 'success');
        unset($run['path']);
        $this->answers = ['runs/'.self::SHARED_HEAD => $this->listing('workflow_runs', [$run])];

        $this->expectExceptionObject(new ForgeReadFailed('GitHub answered without "path".'));

        (void) $this->evidence()->gatePassStartedAt('widget', new ChangeId(self::PULL_4871), new CommitId(self::SHARED_HEAD));
    }

    public function testAJobListedWithoutItsStepsFailsThePassRead(): void
    {
        $job = $this->job(9971, 971, 'success');
        unset($job['steps']);
        $this->answers = [
            'runs/'.self::SHARED_HEAD => $this->listing('workflow_runs', [$this->candidateRun(971, 'success')]),
            'jobs/971' => $this->listing('jobs', [$job]),
        ];

        $this->expectExceptionObject(new ForgeReadFailed('GitHub listed the job 9971 without its steps.'));

        (void) $this->evidence()->gatePassStartedAt('widget', new ChangeId(self::PULL_4871), new CommitId(self::SHARED_HEAD));
    }

    public function testAJobWithoutStepsListedAfterAPassingJobStillFailsThePassRead(): void
    {
        $this->expectExceptionObject(new ForgeReadFailed('GitHub listed the job 9973 without its steps.'));

        $this->readPassOfJobsListed(fn (array $passing, array $stepless): array => [$passing, $stepless]);
    }

    public function testAJobWithoutStepsListedBeforeAPassingJobFailsThePassRead(): void
    {
        $this->expectExceptionObject(new ForgeReadFailed('GitHub listed the job 9973 without its steps.'));

        $this->readPassOfJobsListed(fn (array $passing, array $stepless): array => [$stepless, $passing]);
    }

    public function testAPassReadForAPullRequestOfAnotherRepositoryIsNotFoundWithoutARead(): void
    {
        try {
            (void) $this->evidence()->gatePassStartedAt('widget', new ChangeId('https://github.com/acme/gadget/pull/4871'), new CommitId(self::SHARED_HEAD));
            self::fail('The pull request is not in the project\'s repository.');
        } catch (ChangeNotFound) {
            self::assertSame([], $this->requests);
        }
    }

    public function testAnAuditFailingAloneOnAPullRequestsHeadIsItsSoleFailedGate(): void
    {
        $this->answers = $this->candidateFailing($this->fixture('audit_failed.log'));

        self::assertSame('audit', $this->soleFailedGate());
        self::assertSame([self::CANDIDATE_RUNS, 'jobs/822', 'logs/9822', 'suites/'.self::SHARED_HEAD], $this->requests);
    }

    public function testAFailedPushRunThatListsNoPullRequestTakesTheSoleFailedGateAway(): void
    {
        $this->answers = $this->candidateFailing($this->fixture('audit_failed.log'), [...$this->workflowRun(823, self::SHARED_HEAD, 'failure'), 'workflow_id' => 11, 'path' => '.github/workflows/docs.yml', 'head_branch' => 'fix/advisory']);

        self::assertNull($this->soleFailedGate());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function branchesOfANewerPass(): iterable
    {
        yield 'the same branch' => ['main'];
        yield 'another branch' => ['release'];
    }

    #[DataProvider('branchesOfANewerPass')]
    public function testAFailedPushRunWithANewerPassOfItsWorkflowStillTakesTheSoleFailedGateAway(string $newerBranch): void
    {
        $failed = [...$this->workflowRun(823, self::SHARED_HEAD, 'failure'), 'workflow_id' => 44, 'path' => '.github/workflows/docs.yml'];
        $newer = [...$failed, 'id' => 824, 'run_number' => 24, 'conclusion' => 'success', 'created_at' => '2026-12-11T09:05:00Z', 'head_branch' => $newerBranch];
        $this->answers = $this->candidateFailing($this->fixture('audit_failed.log'), $failed, $newer);
        $head = new CommitId(self::SHARED_HEAD);
        $verdict = new CiState($head, new GitHubCiRuns(new GitHubMoments(), new MockClock())->ofHead(
            new WatchedRepositories(['widget' => ['github' => 'acme/widget']])->addressOf('widget'),
            $head,
            ['workflow_runs' => ['workflow_runs' => [$failed, $newer]], 'check_suites' => ['check_suites' => []]],
        ));

        self::assertSame([CiRunState::Failed, null], [$verdict->decidingState(), $this->soleFailedGate()]);
    }

    public function testAnOlderRunOfTheCiWorkflowThatFailedTheTestsTakesTheSoleFailedGateAwayFromANewerAuditOnlyRun(): void
    {
        $this->answers = [
            ...$this->candidateFailing($this->fixture('audit_failed.log'), [...$this->candidateRun(821, 'failure'), 'created_at' => '2026-12-11T08:00:00Z']),
            'jobs/821' => $this->listing('jobs', [$this->job(9821, 821, 'failure')]),
            'log/9821' => $this->summaryLog('{"result":"fail","failed":["tests"]}'),
        ];

        self::assertNull($this->soleFailedGate());
    }

    public function testAnOlderRunOfTheCiWorkflowThatAlsoFailedOnlyTheAuditLeavesTheSoleFailedGate(): void
    {
        $this->answers = [
            ...$this->candidateFailing($this->fixture('audit_failed.log'), [...$this->candidateRun(821, 'failure'), 'created_at' => '2026-12-11T08:00:00Z']),
            'jobs/821' => $this->listing('jobs', [$this->job(9821, 821, 'failure')]),
            'log/9821' => $this->fixture('audit_failed.log'),
        ];

        self::assertSame('audit', $this->soleFailedGate());
    }

    public function testAnOlderCancelledRunOfTheCiWorkflowTakesTheSoleFailedGateAwayFromANewerAuditOnlyRun(): void
    {
        $this->answers = $this->candidateFailing($this->fixture('audit_failed.log'), [...$this->candidateRun(821, 'cancelled'), 'created_at' => '2026-12-11T08:00:00Z']);

        self::assertNull($this->soleFailedGate());
    }

    public function testAFailedRunThatListsOnlyAnotherPullRequestTakesTheSoleFailedGateAway(): void
    {
        $this->answers = $this->candidateFailing($this->fixture('audit_failed.log'), [...$this->workflowRun(823, self::SHARED_HEAD, 'failure'), 'workflow_id' => 11, 'path' => '.github/workflows/docs.yml', ...$this->ofPullRequest(4872)]);

        self::assertNull($this->soleFailedGate());
    }

    public function testTheFailedSuiteOfAFailedRunThatListsOnlyAnotherPullRequestTakesTheSoleFailedGateAway(): void
    {
        $this->answers = [
            ...$this->candidateFailing($this->fixture('audit_failed.log'), [...$this->workflowRun(823, self::SHARED_HEAD, 'failure'), 'workflow_id' => 11, 'path' => '.github/workflows/docs.yml', 'check_suite_id' => 7003, ...$this->ofPullRequest(4872)]),
            'suites/'.self::SHARED_HEAD => $this->listing('check_suites', [$this->suite(7003, 'failure')]),
        ];

        self::assertNull($this->soleFailedGate());
    }

    public function testAnAuditOnlyGateRunThatListsOnlyAnotherPullRequestLeavesTheSoleFailedGate(): void
    {
        $this->answers = [
            ...$this->candidateFailing($this->fixture('audit_failed.log'), [...$this->workflowRun(823, self::SHARED_HEAD, 'failure'), ...$this->ofPullRequest(4872)]),
            'jobs/823' => $this->listing('jobs', [$this->job(9824, 823, 'failure')]),
            'log/9824' => $this->fixture('audit_failed.log'),
        ];

        self::assertSame('audit', $this->soleFailedGate());
    }

    public function testAFailedSuiteLinkedToAPassingRunTakesTheSoleFailedGateAway(): void
    {
        $this->answers = [
            ...$this->candidateFailing($this->fixture('audit_failed.log'), [...$this->candidateRun(823, 'success'), 'workflow_id' => 11, 'path' => '.github/workflows/docs.yml', 'check_suite_id' => 7003]),
            'suites/'.self::SHARED_HEAD => $this->listing('check_suites', [$this->suite(7003, 'failure')]),
        ];

        self::assertNull($this->soleFailedGate());
    }

    public function testTwoFailedGateStepsInOneJobTakeTheSoleFailedGateAway(): void
    {
        $this->answers = [...$this->candidateFailing($this->fixture('audit_failed.log')), 'jobs/822' => $this->listing('jobs', [[...$this->job(9822, 822, 'failure'), 'steps' => [$this->gateStep('failure'), [...$this->gateStep('failure'), 'number' => 13]]]])];

        self::assertNull($this->soleFailedGate());
    }

    public function testAFailedCheckSuiteOfAnotherAppTakesTheSoleFailedGateAway(): void
    {
        $this->answers = [...$this->candidateFailing($this->fixture('audit_failed.log')), 'suites/'.self::SHARED_HEAD => $this->listing('check_suites', [$this->suite(7001, 'failure'), $this->suite(7002, 'success')])];

        self::assertNull($this->soleFailedGate());
    }

    public function testAFailedCheckSuiteOfTheGateRunItselfLeavesTheSoleFailedGate(): void
    {
        $this->answers = [
            ...$this->candidateFailing($this->fixture('audit_failed.log')),
            'runs/'.self::SHARED_HEAD => $this->listing('workflow_runs', [[...$this->candidateRun(822, 'failure'), 'check_suite_id' => 7001]]),
            'suites/'.self::SHARED_HEAD => $this->listing('check_suites', [$this->suite(7001, 'failure')]),
        ];

        self::assertSame('audit', $this->soleFailedGate());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function suiteResultsThatDisagreeWithTheirFailedRun(): iterable
    {
        yield 'a pass' => ['success'];
        yield 'a cancel' => ['cancelled'];
        yield 'a timeout' => ['timed_out'];
    }

    #[DataProvider('suiteResultsThatDisagreeWithTheirFailedRun')]
    public function testTheGateRunsOwnSuiteDisagreeingWithItsFailureTakesTheSoleFailedGateAway(string $conclusion): void
    {
        $this->answers = [
            ...$this->candidateFailing($this->fixture('audit_failed.log')),
            'runs/'.self::SHARED_HEAD => $this->listing('workflow_runs', [[...$this->candidateRun(822, 'failure'), 'check_suite_id' => 7001]]),
            'suites/'.self::SHARED_HEAD => $this->listing('check_suites', [$this->suite(7001, $conclusion)]),
        ];

        self::assertNull($this->soleFailedGate());
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function ordersOfARepeatedSuite(): iterable
    {
        yield 'the failure first' => [['failure', 'success']];
        yield 'the pass first' => [['success', 'failure']];
    }

    /**
     * @param list<string> $conclusions
     */
    #[DataProvider('ordersOfARepeatedSuite')]
    public function testASuiteListedTwiceTakesTheSoleFailedGateAwayInEitherOrder(array $conclusions): void
    {
        $this->answers = [
            ...$this->candidateFailing($this->fixture('audit_failed.log')),
            'runs/'.self::SHARED_HEAD => $this->listing('workflow_runs', [[...$this->candidateRun(822, 'failure'), 'check_suite_id' => 7001]]),
            'suites/'.self::SHARED_HEAD => $this->listing('check_suites', [$this->suite(7001, 'failure'), ...array_map(fn (string $conclusion): array => $this->suite(7002, $conclusion), $conclusions)]),
        ];

        self::assertNull($this->soleFailedGate());
    }

    public function testAPassingSuiteNoRunLinksLeavesTheSoleFailedGate(): void
    {
        $this->answers = [...$this->candidateFailing($this->fixture('audit_failed.log')), 'suites/'.self::SHARED_HEAD => $this->listing('check_suites', [$this->suite(7002, 'success')])];

        self::assertSame('audit', $this->soleFailedGate());
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function siblingStepsThatDidNotPass(): iterable
    {
        yield 'a cancelled second gate step' => [['name' => 'Run the gates', 'number' => 13, 'status' => 'completed', 'conclusion' => 'cancelled']];
        yield 'a completed step without its conclusion' => [['name' => 'Remove the gate container', 'number' => 13, 'status' => 'completed', 'conclusion' => null]];
    }

    /**
     * @param array<string, mixed> $sibling
     */
    #[DataProvider('siblingStepsThatDidNotPass')]
    public function testASiblingStepThatDidNotPassTakesTheSoleFailedGateAway(array $sibling): void
    {
        $this->answers = [...$this->candidateFailing($this->fixture('audit_failed.log')), 'jobs/822' => $this->listing('jobs', [[...$this->job(9822, 822, 'failure'), 'steps' => [$this->gateStep('failure'), $sibling]]])];

        self::assertNull($this->soleFailedGate());
    }

    public function testASkippedSiblingStepLeavesTheSoleFailedGate(): void
    {
        $skipped = ['name' => 'Remove the gate container', 'number' => 13, 'status' => 'completed', 'conclusion' => 'skipped'];
        $this->answers = [...$this->candidateFailing($this->fixture('audit_failed.log')), 'jobs/822' => $this->listing('jobs', [[...$this->job(9822, 822, 'failure'), 'steps' => [$this->gateStep('failure'), $skipped]]])];

        self::assertSame('audit', $this->soleFailedGate());
    }

    public function testTheAuditFailingBesideTheTestsIsNoSoleFailedGate(): void
    {
        $this->answers = $this->candidateFailing($this->summaryLog('{"result":"fail","failed":["audit","tests"]}'));

        self::assertNull($this->soleFailedGate());
    }

    public function testTheAuditFailingInTwoJobsIsStillTheSoleFailedGate(): void
    {
        $this->answers = [...$this->candidateFailing($this->fixture('audit_failed.log')), 'jobs/822' => $this->listing('jobs', [$this->job(9822, 822, 'failure'), $this->job(9823, 822, 'failure')]), 'log/9823' => $this->fixture('audit_failed.log')];

        self::assertSame('audit', $this->soleFailedGate());
    }

    public function testAFailedRunOfAnotherWorkflowTakesTheSoleFailedGateAway(): void
    {
        $this->answers = $this->candidateFailing($this->fixture('audit_failed.log'), [...$this->candidateRun(823, 'failure'), 'workflow_id' => 11, 'path' => '.github/workflows/docs.yml']);

        self::assertNull($this->soleFailedGate());
    }

    public function testACancelledRunOfAnotherWorkflowTakesTheSoleFailedGateAway(): void
    {
        $this->answers = $this->candidateFailing($this->fixture('audit_failed.log'), [...$this->candidateRun(823, 'cancelled'), 'workflow_id' => 11, 'path' => '.github/workflows/docs.yml']);

        self::assertNull($this->soleFailedGate());
    }

    public function testARunOfAnotherWorkflowThatPassedOrStillRunsLeavesTheSoleFailedGate(): void
    {
        $this->answers = $this->candidateFailing(
            $this->fixture('audit_failed.log'),
            [...$this->candidateRun(823, 'success'), 'workflow_id' => 11, 'path' => '.github/workflows/docs.yml'],
            [...$this->candidateRun(824, 'failure'), 'workflow_id' => 12, 'path' => '.github/workflows/lint.yml', 'status' => 'in_progress', 'conclusion' => null],
        );

        self::assertSame('audit', $this->soleFailedGate());
    }

    public function testACancelledJobBesideTheFailedGatesTakesTheSoleFailedGateAway(): void
    {
        $this->answers = [...$this->candidateFailing($this->fixture('audit_failed.log')), 'jobs/822' => $this->listing('jobs', [$this->job(9822, 822, 'failure'), $this->job(9823, 822, 'cancelled')])];

        self::assertNull($this->soleFailedGate());
    }

    public function testAStepFailingAfterTheFailedGateStepTakesTheSoleFailedGateAway(): void
    {
        $cleanup = ['name' => 'Remove the gate container', 'number' => 13, 'status' => 'completed', 'conclusion' => 'failure'];
        $this->answers = [...$this->candidateFailing($this->fixture('audit_failed.log')), 'jobs/822' => $this->listing('jobs', [[...$this->job(9822, 822, 'failure'), 'steps' => [$this->gateStep('failure'), $cleanup]]])];

        self::assertNull($this->soleFailedGate());
        self::assertSame([self::CANDIDATE_RUNS, 'jobs/822'], $this->requests);
    }

    public function testAFailedJobWithoutAVouchedSummaryTakesTheSoleFailedGateAway(): void
    {
        $this->answers = $this->candidateFailing("2026-12-11T09:00:01.0000000Z ##[error]No time left for the gates.\n");

        self::assertNull($this->soleFailedGate());
    }

    public function testAHeadWhoseRunPassedHasNoSoleFailedGateAndNoJobIsRead(): void
    {
        $this->answers = ['runs/'.self::SHARED_HEAD => $this->listing('workflow_runs', [$this->candidateRun(822, 'success')])];

        self::assertNull($this->soleFailedGate());
        self::assertSame([self::CANDIDATE_RUNS], $this->requests);
    }

    public function testACompletedJobWithoutItsConclusionFailsTheSoleGateRead(): void
    {
        $this->answers = [...$this->candidateFailing($this->fixture('audit_failed.log')), 'jobs/822' => $this->listing('jobs', [[...$this->job(9822, 822, 'failure'), 'conclusion' => null]])];

        $this->expectExceptionObject(new ForgeReadFailed('GitHub listed the completed entry 9822 without its conclusion.'));

        (void) $this->evidence()->soleFailedGateOf('widget', new ChangeId(self::PULL_4871), new CommitId(self::SHARED_HEAD));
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
     * @return array<string, mixed>
     */
    private function workflowRun(int $id, string $head, string $conclusion): array
    {
        return [
            'id' => $id,
            'workflow_id' => (int) self::WORKFLOW,
            'run_number' => $id - 800,
            'run_attempt' => 1,
            'event' => 'push',
            'head_branch' => 'main',
            'head_sha' => $head,
            'status' => 'completed',
            'conclusion' => $conclusion,
            'created_at' => '2026-12-11T09:00:00Z',
            'pull_requests' => [],
            'path' => '.github/workflows/ci.yml',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function candidateRun(int $id, string $conclusion): array
    {
        return [...$this->workflowRun($id, self::SHARED_HEAD, $conclusion), ...$this->ofPullRequest(4871), 'head_branch' => 'fix/advisory'];
    }

    /**
     * @return array<string, mixed>
     */
    private function suite(int $id, string $conclusion): array
    {
        return ['id' => $id, 'head_sha' => self::SHARED_HEAD, 'status' => 'completed', 'conclusion' => $conclusion, 'app' => ['slug' => 'other-checks']];
    }

    /**
     * @return array<string, mixed>
     */
    private function gateStep(string $conclusion): array
    {
        return ['name' => 'Run the gates', 'number' => 12, 'status' => 'completed', 'conclusion' => $conclusion, 'started_at' => self::GATE_STEP_START, 'completed_at' => self::GATE_STEP_END];
    }

    /**
     * @param list<array<string, mixed>> $jobs
     */
    private function serveJobsOfRun(int $run, array $jobs): void
    {
        $this->answers = [
            'runs/'.self::SHARED_HEAD => $this->listing('workflow_runs', [$this->candidateRun($run, 'success')]),
            'jobs/'.$run => $this->listing('jobs', $jobs),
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
        return ['id' => $id, 'run_id' => $run, 'run_attempt' => 1, 'name' => 'check', 'status' => 'completed', 'conclusion' => $conclusion, 'steps' => [$this->gateStep($conclusion)]];
    }

    /**
     * @param callable(array<string, mixed>, array<string, mixed>): list<array<string, mixed>> $order
     */
    private function readPassOfJobsListed(callable $order): void
    {
        $stepless = $this->job(9973, 973, 'success');
        unset($stepless['steps']);
        $this->answers = [
            'runs/'.self::SHARED_HEAD => $this->listing('workflow_runs', [$this->candidateRun(973, 'success')]),
            'jobs/973' => $this->listing('jobs', $order($this->job(9972, 973, 'success'), $stepless)),
        ];

        (void) $this->evidence()->gatePassStartedAt('widget', new ChangeId(self::PULL_4871), new CommitId(self::SHARED_HEAD));
    }

    private function fixture(string $name): string
    {
        return (string) file_get_contents(__DIR__.'/Fixtures/gate_evidence/'.$name);
    }

    // The log reader is rebuilt around a scripted download, because the container gives it a bare client of its own that no test can reach.
    private function evidence(): CiGateEvidence
    {
        self::bootKernel();
        $container = self::getContainer();
        $clock = $container->get(ClockInterface::class);
        self::assertInstanceOf(ClockInterface::class, $clock);
        $trust = new RecordedTrust($clock);
        $github = new MockHttpClient(fn (string $method, string $url, array $options): ResponseInterface => $this->github($trust, $url, $options), 'https://api.github.com');
        $container->set('http_client', $github);
        $container->set('github.client', $github);
        $container->set(WatchedRepositories::class, new WatchedRepositories(['widget' => ['github' => 'acme/widget']]));
        $calls = $container->get(GitHubCalls::class);
        $tokens = $container->get(CheckedInstallationTokens::class);
        self::assertInstanceOf(GitHubCalls::class, $calls);
        self::assertInstanceOf(CheckedInstallationTokens::class, $tokens);
        $container->set(GitHubJobLogs::class, new GitHubJobLogs($calls, $tokens, new MockHttpClient($this->download(...))));
        $evidence = $container->get('intakt.test.ci_gate_evidence');
        self::assertInstanceOf(GitHubCiGateEvidence::class, $evidence);

        return $evidence;
    }

    /**
     * @param array<mixed> $options
     */
    private function github(RecordedTrust $trust, string $url, array $options): ResponseInterface
    {
        $address = new Uri($url);
        $path = $address->getPath();
        if (1 === preg_match('#^/repos/acme/widget/actions/jobs/(\d+)/logs$#', $path, $job)) {
            $this->requests[] = 'logs/'.$job[1];

            return new MockResponse('', ['http_code' => 302, 'response_headers' => ['Location' => self::LOGS.$job[1]]]);
        }
        if (1 === preg_match('#^/repos/acme/widget/actions/runs/(\d+)/jobs$#', $path, $run)) {
            $this->requests[] = 'jobs/'.$run[1];

            return $this->answered('jobs/'.$run[1]);
        }
        if (1 === preg_match('#^/repos/acme/widget/commits/([0-9a-f]{40})/check-suites$#', $path, $commit)) {
            $this->requests[] = 'suites/'.$commit[1];

            return new MockResponse($this->answers['suites/'.$commit[1]] ?? $this->listing('check_suites', []));
        }
        if ('/repos/acme/widget/actions/runs' === $path) {
            $query = (string) $address->getQuery();
            $this->requests[] = 'runs?'.$query;
            parse_str($query, $parameters);

            return $this->answered('runs/'.(is_string($parameters['head_sha'] ?? null) ? $parameters['head_sha'] : ''));
        }

        return $trust->answer($url, $options);
    }

    private function download(string $method, string $url): ResponseInterface
    {
        return $this->answered('log/'.substr($url, strlen(self::LOGS)));
    }

    private function answered(string $key): MockResponse
    {
        return new MockResponse($this->answers[$key] ?? throw new LogicException('No scripted answer for '.$key));
    }

    private function main(string $head): ForgeBranch
    {
        return new ForgeBranch('main', new CommitId($head), true, true, false);
    }

    // Literal, because the step moments are texts GitHub sends and the moment they name must not depend on the parser under test.
    private static function gateStepEnd(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-12-11T09:09:00Z');
    }

    /**
     * @return array<string, mixed>
     */
    private function ofPullRequest(int $number): array
    {
        return ['event' => 'pull_request', 'pull_requests' => [['number' => $number]]];
    }

    private function summaryLog(string ...$summaries): string
    {
        $log = "2026-12-11T08:59:00.0000000Z ##[group]Run set -eu\n"
            ."2026-12-11T08:59:00.0010000Z   \"\$CI_IMAGE\" sh /workspace/.github/ci/run-on-copy.sh bin/check \"\$@\"\n"
            ."2026-12-11T08:59:00.0020000Z ##[endgroup]\n";
        foreach (array_values($summaries) as $minute => $summary) {
            $log .= sprintf("2026-12-11T09:0%d:00.0000000Z %s\n", $minute, $summary);
        }

        return $log."2026-12-11T09:09:00.0000000Z ##[error]Process completed with exit code 1.\n";
    }

    /**
     * @return array<string, string>
     */
    private function failedMainRunLogging(string $log): array
    {
        return [
            'runs/'.self::MAIN_HEAD => $this->listing('workflow_runs', [$this->workflowRun(851, self::MAIN_HEAD, 'failure')]),
            'jobs/851' => $this->listing('jobs', [$this->job(9851, 851, 'failure')]),
            'log/9851' => $log,
        ];
    }

    /**
     * @param array<string, mixed> ...$otherRuns
     *
     * @return array<string, string>
     */
    private function candidateFailing(string $log, array ...$otherRuns): array
    {
        return [
            'runs/'.self::SHARED_HEAD => $this->listing('workflow_runs', [$this->candidateRun(822, 'failure'), ...array_values($otherRuns)]),
            'jobs/822' => $this->listing('jobs', [$this->job(9822, 822, 'failure')]),
            'log/9822' => $log,
        ];
    }

    private function soleFailedGate(): ?string
    {
        return $this->evidence()->soleFailedGateOf('widget', new ChangeId(self::PULL_4871), new CommitId(self::SHARED_HEAD));
    }

    private static function gateStepStart(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-12-11T08:59:00Z');
    }
}
