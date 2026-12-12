<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubForge;

use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ChangeNotFound;
use Intakt\Plugin\Forge\Contract\CiRun;
use Intakt\Plugin\Forge\Contract\CiRunOrigin;
use Intakt\Plugin\Forge\Contract\CiState;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\GitHubForge\Domain\DecidingWorkflowRun;
use Intakt\Plugin\GitHubForge\Domain\ExpectedInstallation;
use Intakt\Plugin\GitHubForge\Infrastructure\AppJwt;
use Intakt\Plugin\GitHubForge\Infrastructure\CheckedInstallationTokens;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubCalls;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubCiRuns;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubFailedJobs;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubMoments;
use Intakt\Plugin\GitHubForge\Infrastructure\InstallationReadBack;
use Intakt\Plugin\GitHubForge\Infrastructure\InstallationReader;
use Intakt\Plugin\GitHubForge\Infrastructure\InstallationTokenMinter;
use Intakt\Plugin\GitHubForge\Infrastructure\InstallationTokens;
use Intakt\Plugin\GitHubForge\Infrastructure\IssueRead;
use Intakt\Plugin\GitHubForge\Infrastructure\NextLinks;
use Intakt\Plugin\GitHubForge\Infrastructure\PartIssueCalls;
use Intakt\Plugin\GitHubForge\Infrastructure\PullRequestAddress;
use Intakt\Plugin\GitHubForge\Infrastructure\RepositoryAddress;
use Intakt\Plugin\GitHubForge\Infrastructure\WatchedRepositories;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\ResponseInterface;

#[CoversClass(GitHubFailedJobs::class)]
#[CoversClass(DecidingWorkflowRun::class)]
#[UsesClass(PartIssueCalls::class)]
#[UsesClass(IssueRead::class)]
#[UsesClass(NextLinks::class)]
#[UsesClass(GitHubMoments::class)]
#[UsesClass(PullRequestAddress::class)]
#[UsesClass(RepositoryAddress::class)]
#[UsesClass(WatchedRepositories::class)]
#[UsesClass(GitHubCalls::class)]
#[UsesClass(CheckedInstallationTokens::class)]
#[UsesClass(InstallationTokens::class)]
#[UsesClass(CiState::class)]
#[UsesClass(CiRun::class)]
#[UsesClass(CiRunOrigin::class)]
#[UsesClass(GitHubCiRuns::class)]
final class GitHubFailedJobsTest extends TestCase
{
    private const string PULL = 'https://github.com/acme/widget/pull/7';
    private const string HEAD = '1111111111111111111111111111111111111111';
    private const string RUNS = 'GET /repos/acme/widget/actions/runs';
    private const string SUITES = 'GET /repos/acme/widget/commits/'.self::HEAD.'/check-suites';

    /** @var list<string> */
    private array $requests = [];

    /** @var array<string, string|int> */
    private array $answers = [];

    /** @var array<string, string> */
    private array $headers = [];

    private bool $withQueries = false;

    public function testANewerPassedRunListingThisAndAnotherPullRequestReplacesThisPullRequestsOlderFailure(): void
    {
        $this->answers = ['runs' => $this->fixture('runs_shared_success_newer.json')];

        self::assertSame([0, [self::RUNS, self::SUITES]], [$this->countOfPullRequestSeven(), $this->requests]);
    }

    public function testANewerPassedRunOfAnotherPullRequestOfTheSameHeadLeavesThisPullRequestsFailure(): void
    {
        $this->answers = ['runs' => $this->fixture('runs_other_pull_request_newer.json'), 'jobs/511' => $this->fixture('jobs_511.json')];

        self::assertSame([2, [self::RUNS, self::SUITES, 'GET /repos/acme/widget/actions/runs/511/jobs']], [$this->countOfPullRequestSeven(), $this->requests]);
    }

    public function testOnlyTheNewestFailedRunOfEachWorkflowAndEventOfThisHeadCountsItsFailedJobs(): void
    {
        $this->answers = ['runs' => $this->fixture('runs_workflows_and_events.json'), 'jobs/601' => $this->fixture('jobs_601.json'), 'jobs/602' => $this->fixture('jobs_602.json')];

        self::assertSame([3, [self::RUNS, self::SUITES, 'GET /repos/acme/widget/actions/runs/601/jobs', 'GET /repos/acme/widget/actions/runs/602/jobs']], [$this->countOfPullRequestSeven(), $this->requests]);
    }

    public function testTheRunsAreAskedForTheExactHeadAndTheJobsOfTheLatestAttempt(): void
    {
        $this->answers = ['runs' => $this->fixture('runs_other_pull_request_newer.json'), 'jobs/511' => $this->fixture('jobs_511.json')];
        $this->withQueries = true;

        self::assertSame(2, $this->countOfPullRequestSeven());
        self::assertSame([self::RUNS.'?head_sha='.self::HEAD.'&per_page=100', self::SUITES.'?per_page=100', 'GET /repos/acme/widget/actions/runs/511/jobs?filter=latest&per_page=100'], $this->requests);
    }

    /**
     * @return iterable<string, array{int, int, int}>
     */
    public static function sameSecondRuns(): iterable
    {
        yield 'the passed run has the higher number' => [8, 7, 0];
        yield 'the failed run has the higher number' => [7, 8, 1];
    }

    #[DataProvider('sameSecondRuns')]
    public function testOfTwoRunsInTheSameSecondTheHigherRunNumberDecides(int $passedNumber, int $failedNumber, int $count): void
    {
        $this->answers = [
            'runs' => $this->listing('workflow_runs', [$this->workflowRun(702, $failedNumber, 'failure'), $this->workflowRun(701, $passedNumber, 'success')]),
            'jobs/702' => $this->listing('jobs', [['id' => 1, 'run_id' => 702, 'run_attempt' => 1, 'status' => 'completed', 'conclusion' => 'failure']]),
        ];

        self::assertSame($count, $this->countOfPullRequestSeven());
    }

    public function testAPullRequestOfAnotherRepositoryIsNotFoundWithoutARead(): void
    {
        try {
            $this->failedJobs()->countOf('widget', new ChangeId('https://github.com/acme/gadget/pull/7'), new CommitId(self::HEAD));
            self::fail('The pull request is not in the project\'s repository.');
        } catch (ChangeNotFound) {
            self::assertSame([], $this->requests);
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function runListingsThatAreNoRead(): iterable
    {
        yield 'not JSON' => ['<html>'];
        yield 'a list' => ['[]'];
        yield 'no runs' => ['{"total_count":0}'];
        yield 'runs that are an object' => ['{"workflow_runs":{"a":{}}}'];
        yield 'a run that is not an object' => ['{"workflow_runs":[7]}'];
        yield 'more runs than listed' => ['{"total_count":3,"workflow_runs":[]}'];
        yield 'a run without its head' => ['{"workflow_runs":[{"id":1,"pull_requests":[{"number":7}]}]}'];
        yield 'a run without its pull requests' => ['{"workflow_runs":[{"id":1,"head_sha":"'.self::HEAD.'"}]}'];
        yield 'a pull request without its number' => ['{"workflow_runs":[{"id":1,"head_sha":"'.self::HEAD.'","pull_requests":[{"url":"x"}]}]}'];
        yield 'a run without its workflow' => ['{"workflow_runs":[{"id":1,"head_sha":"'.self::HEAD.'","event":"push","pull_requests":[{"number":7}]}]}'];
    }

    #[DataProvider('runListingsThatAreNoRead')]
    public function testARunListingThatIsNotWhatGitHubSendsFailsTheRead(string $answer): void
    {
        $this->answers = ['runs' => $answer];

        $this->expectException(ForgeReadFailed::class);
        $this->countOfPullRequestSeven();
    }

    public function testARunListingWithANextPageFailsTheRead(): void
    {
        $this->answers = ['runs' => $this->fixture('runs_shared_success_newer.json')];
        $this->headers = ['Link' => '<https://api.github.com/repos/acme/widget/actions/runs?page=2>; rel="next"'];

        $this->expectException(ForgeReadFailed::class);
        $this->countOfPullRequestSeven();
    }

    public function testARefusedRunListingFailsTheRead(): void
    {
        $this->answers = ['runs' => 500];

        $this->expectException(ForgeReadFailed::class);
        $this->countOfPullRequestSeven();
    }

    public function testAJobListedForAnotherRunFailsTheRead(): void
    {
        $this->answers = ['runs' => $this->fixture('runs_other_pull_request_newer.json'), 'jobs/511' => $this->listing('jobs', [['id' => 1, 'run_id' => 512, 'run_attempt' => 1, 'status' => 'completed', 'conclusion' => 'failure']])];

        $this->expectExceptionObject(new ForgeReadFailed('GitHub listed a job of another run for run 511.'));
        $this->countOfPullRequestSeven();
    }

    public function testAJobListingWithMoreJobsThanListedFailsTheRead(): void
    {
        $this->answers = ['runs' => $this->fixture('runs_other_pull_request_newer.json'), 'jobs/511' => '{"total_count":101,"jobs":[]}'];

        $this->expectException(ForgeReadFailed::class);
        $this->countOfPullRequestSeven();
    }

    public function testAnOlderFailedRunDecidesOverANewerCancelledRunOfTheSameWorkflowAndEventAndOnlyItsFailedJobsCount(): void
    {
        $job = ['run_id' => 701, 'run_attempt' => 1, 'status' => 'completed', 'conclusion' => 'failure'];
        $this->answers = [
            'runs' => $this->listing('workflow_runs', [$this->workflowRun(702, 8, 'cancelled'), $this->workflowRun(701, 7, 'failure')]),
            'jobs/701' => $this->listing('jobs', [['id' => 1, ...$job], ['id' => 2, ...$job]]),
            'jobs/702' => $this->listing('jobs', [['id' => 3, 'run_id' => 702, 'run_attempt' => 1, 'status' => 'completed', 'conclusion' => 'cancelled']]),
        ];

        self::assertSame([2, [self::RUNS, self::SUITES, 'GET /repos/acme/widget/actions/runs/701/jobs']], [$this->countOfPullRequestSeven(), $this->requests]);
    }

    public function testANewerFailedRunOfTheSameWorkflowAndEventDecidesOverAnOlderCancelledRun(): void
    {
        $this->answers = [
            'runs' => $this->listing('workflow_runs', [$this->workflowRun(702, 8, 'failure'), $this->workflowRun(701, 7, 'cancelled')]),
            'jobs/702' => $this->listing('jobs', [['id' => 1, 'run_id' => 702, 'run_attempt' => 1, 'status' => 'completed', 'conclusion' => 'failure']]),
        ];

        self::assertSame([1, [self::RUNS, self::SUITES, 'GET /repos/acme/widget/actions/runs/702/jobs']], [$this->countOfPullRequestSeven(), $this->requests]);
    }

    public function testANewerRunThatGitHubListsFirstForAnotherPullRequestDoesNotReplaceThisPullRequestsCancelledRun(): void
    {
        $this->answers = [
            'runs' => $this->listing('workflow_runs', [['pull_requests' => [['number' => 83], ['number' => 7]]] + $this->workflowRun(702, 8, 'success'), $this->workflowRun(701, 7, 'cancelled')]),
            'jobs/701' => $this->listing('jobs', [['id' => 1, 'run_id' => 701, 'run_attempt' => 1, 'status' => 'completed', 'conclusion' => 'cancelled']]),
        ];

        self::assertSame([1, [self::RUNS, self::SUITES, 'GET /repos/acme/widget/actions/runs/701/jobs']], [$this->countOfPullRequestSeven(), $this->requests]);
    }

    public function testANewerPassedRunThatGitHubListsFirstForAnotherPullRequestStillReplacesThisPullRequestsOlderFailure(): void
    {
        $this->answers = ['runs' => $this->listing('workflow_runs', [['pull_requests' => [['number' => 83], ['number' => 7]]] + $this->workflowRun(702, 8, 'success'), $this->workflowRun(701, 7, 'failure')])];

        self::assertSame([0, [self::RUNS, self::SUITES]], [$this->countOfPullRequestSeven(), $this->requests]);
    }

    public function testACancelledRunWhoseLatestAttemptListsNoJobsCountsZeroJobsInsteadOfFailingTheRead(): void
    {
        $this->answers = ['runs' => $this->listing('workflow_runs', [$this->workflowRun(702, 8, 'cancelled')]), 'jobs/702' => '{"total_count":0,"jobs":[]}'];

        self::assertSame(0, $this->countOfPullRequestSeven());
    }

    public function testACancelledRunWhoseJobsAllPassedCountsZeroJobs(): void
    {
        $this->answers = [
            'runs' => $this->listing('workflow_runs', [$this->workflowRun(702, 8, 'cancelled')]),
            'jobs/702' => $this->listing('jobs', [['id' => 1, 'run_id' => 702, 'run_attempt' => 1, 'status' => 'completed', 'conclusion' => 'success']]),
        ];

        self::assertSame(0, $this->countOfPullRequestSeven());
    }

    public function testAnUnreplacedCancelledRunCountsItsCancelledJobsAndNotItsPassedOnes(): void
    {
        $job = ['run_id' => 702, 'run_attempt' => 1, 'status' => 'completed'];
        $this->answers = [
            'runs' => $this->listing('workflow_runs', [$this->workflowRun(702, 8, 'cancelled')]),
            'jobs/702' => $this->listing('jobs', [['id' => 1, 'conclusion' => 'cancelled', ...$job], ['id' => 2, 'conclusion' => 'success', ...$job]]),
        ];

        self::assertSame(1, $this->countOfPullRequestSeven());
    }

    public function testWhenAnotherWorkflowFailedAnUnreplacedCancelledRunCountsOnlyItsFailedJobsAndNotItsCancelledOnes(): void
    {
        $job = ['run_id' => 702, 'run_attempt' => 1, 'status' => 'completed'];
        $this->answers = [
            'runs' => $this->listing('workflow_runs', [['workflow_id' => 11] + $this->workflowRun(702, 8, 'cancelled'), $this->workflowRun(701, 7, 'failure')]),
            'jobs/701' => $this->listing('jobs', [['id' => 1, 'run_id' => 701, 'run_attempt' => 1, 'status' => 'completed', 'conclusion' => 'failure']]),
            'jobs/702' => $this->listing('jobs', [['id' => 2, 'conclusion' => 'cancelled', ...$job], ['id' => 3, 'conclusion' => 'timed_out', ...$job]]),
        ];

        self::assertSame(2, $this->countOfPullRequestSeven());
    }

    /**
     * @return iterable<string, array{list<array<mixed>>, int}>
     */
    public static function suitesBesideAnUnreplacedCancelledRun(): iterable
    {
        yield 'an outside suite failed, so the cause is ci_failed' => [[['id' => 90, 'head_sha' => self::HEAD, 'status' => 'completed', 'conclusion' => 'failure', 'created_at' => '2026-11-02T09:00:00Z', 'pull_requests' => []]], 0];
        yield 'no outside suite, so the cause is ci_cancelled' => [[], 1];
    }

    /**
     * @param list<array<mixed>> $suites
     */
    #[DataProvider('suitesBesideAnUnreplacedCancelledRun')]
    public function testAnUnreplacedCancelledRunCountsItsCancelledJobsOnlyWhenTheHeadsChecksFoldToCancelled(array $suites, int $count): void
    {
        $this->answers = [
            'runs' => $this->listing('workflow_runs', [$this->workflowRun(702, 8, 'cancelled')]),
            'suites' => $this->listing('check_suites', $suites),
            'jobs/702' => $this->listing('jobs', [['id' => 1, 'run_id' => 702, 'run_attempt' => 1, 'status' => 'completed', 'conclusion' => 'cancelled']]),
        ];

        self::assertSame([$count, [self::RUNS, self::SUITES, 'GET /repos/acme/widget/actions/runs/702/jobs']], [$this->countOfPullRequestSeven(), $this->requests]);
    }

    public function testAJobACancelledSiblingLeftCancelledInAFailedRunDoesNotCount(): void
    {
        $job = ['run_id' => 702, 'run_attempt' => 1, 'status' => 'completed'];
        $this->answers = [
            'runs' => $this->listing('workflow_runs', [$this->workflowRun(702, 8, 'failure')]),
            'jobs/702' => $this->listing('jobs', [['id' => 1, 'conclusion' => 'failure', ...$job], ['id' => 2, 'conclusion' => 'cancelled', ...$job]]),
        ];

        self::assertSame(1, $this->countOfPullRequestSeven());
    }

    public function testARerunStartedAfterTheRunWasReadFailsTheReadInsteadOfDroppingTheCount(): void
    {
        $queued = '{"total_count":1,"jobs":[{"id":9999,"run_id":511,"run_attempt":2,"status":"queued","conclusion":null}]}';
        $this->answers = ['runs' => $this->fixture('runs_other_pull_request_newer.json'), 'jobs/511' => $queued];

        $this->expectExceptionObject(new ForgeReadFailed('GitHub listed a job of another attempt than 1 for run 511.'));
        $this->countOfPullRequestSeven();
    }

    public function testADecidingFailedRunOnItsSecondAttemptCountsTheFailedJobsOfThatAttempt(): void
    {
        $job = ['run_id' => 702, 'run_attempt' => 2, 'status' => 'completed'];
        $this->answers = [
            'runs' => $this->listing('workflow_runs', [array_replace($this->workflowRun(702, 8, 'failure'), ['run_attempt' => 2])]),
            'jobs/702' => $this->listing('jobs', [['id' => 1, 'conclusion' => 'failure', ...$job], ['id' => 2, 'conclusion' => 'success', ...$job], ['id' => 3, 'conclusion' => 'timed_out', ...$job]]),
        ];

        self::assertSame(2, $this->countOfPullRequestSeven());
    }

    // The watcher cannot judge such a head either, so it never sends one back.
    public function testAFullPageOfRunsFailsTheReadAsTheWatchersMappingDoes(): void
    {
        $runs = $this->decodedRuns('runs_other_pull_request_newer.json');
        for ($index = 0; $index < 98; ++$index) {
            $runs[] = array_replace($runs[0], ['id' => 1000 + $index, 'run_number' => 100 + $index]);
        }
        $this->answers = ['runs' => json_encode(['total_count' => 100, 'workflow_runs' => $runs], JSON_THROW_ON_ERROR), 'jobs/511' => $this->fixture('jobs_511.json')];

        $this->expectExceptionObject(new ForgeReadFailed('GitHub listed 100 or more "workflow_runs" for one head.'));
        $this->countOfPullRequestSeven();
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function malformedNewestRuns(): iterable
    {
        yield 'an unknown status' => [['status' => 'unrecognized']];
        yield 'pull requests that are an object' => [['pull_requests' => ['entry' => ['number' => 7]]]];
    }

    /**
     * @param array<string, mixed> $patch
     */
    #[DataProvider('malformedNewestRuns')]
    public function testAMalformedNewestRunFailsTheReadInsteadOfHidingAnOlderFailure(array $patch): void
    {
        $runs = $this->decodedRuns('runs_shared_success_newer.json');
        $runs[0] = array_replace($runs[0], $patch);
        $this->answers = ['runs' => $this->listing('workflow_runs', $runs)];

        $this->expectException(ForgeReadFailed::class);
        $this->countOfPullRequestSeven();
    }

    public function testAFailedRunWhoseLatestAttemptListsNoJobsYetFailsTheRead(): void
    {
        $this->answers = ['runs' => $this->fixture('runs_other_pull_request_newer.json'), 'jobs/511' => '{"total_count":0,"jobs":[]}'];

        $this->expectExceptionObject(new ForgeReadFailed('GitHub listed no jobs for the failed run 511.'));
        $this->countOfPullRequestSeven();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function objectShapedPullRequests(): iterable
    {
        yield 'an object keyed by zero' => ['{"0":{"number":7}}'];
        yield 'an empty object' => ['{}'];
    }

    #[DataProvider('objectShapedPullRequests')]
    public function testPullRequestsThatAreAJsonObjectFailTheReadEvenWhenTheyDecodeToAList(string $pullRequests): void
    {
        $runs = $this->fixture('runs_shared_success_newer.json');
        $listing = json_decode($runs, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($listing);
        self::assertIsArray($listing['workflow_runs']);
        $listing['workflow_runs'] = [array_replace($this->decodedRuns('runs_shared_success_newer.json')[0], ['pull_requests' => '@@MEMBERS@@']), ...array_slice($listing['workflow_runs'], 1)];
        $this->answers = ['runs' => str_replace('"@@MEMBERS@@"', $pullRequests, json_encode($listing, JSON_THROW_ON_ERROR))];

        $this->expectException(ForgeReadFailed::class);
        $this->countOfPullRequestSeven();
    }

    // The listing is validated before the head and pull-request filter, so a malformed run of another head is a malformed answer too.
    public function testAnObjectShapedMembershipOnARunOfAnotherHeadFailsTheRead(): void
    {
        $runs = $this->decodedRuns('runs_other_pull_request_newer.json');
        $runs[0] = array_replace($runs[0], ['head_sha' => str_repeat('2', 40), 'pull_requests' => '@@MEMBERS@@']);
        $this->answers = [
            'runs' => str_replace('"@@MEMBERS@@"', '{"0":{"number":7}}', json_encode(['total_count' => 2, 'workflow_runs' => $runs], JSON_THROW_ON_ERROR)),
            'jobs/511' => $this->fixture('jobs_511.json'),
        ];

        $this->expectExceptionObject(new ForgeReadFailed('GitHub answered without a list of "workflow_runs".'));
        $this->countOfPullRequestSeven();
    }

    /**
     * @return list<array<mixed>>
     */
    private function decodedRuns(string $fixture): array
    {
        $listing = json_decode($this->fixture($fixture), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($listing);
        self::assertIsArray($listing['workflow_runs']);

        return array_map(static fn (mixed $run): array => is_array($run) ? $run : throw new LogicException('A recorded run is no object.'), array_values($listing['workflow_runs']));
    }

    private function fixture(string $name): string
    {
        $content = file_get_contents(__DIR__.'/Fixtures/failed_jobs/'.$name);

        return false === $content ? throw new LogicException('Missing fixture '.$name) : $content;
    }

    private function countOfPullRequestSeven(): int
    {
        return $this->failedJobs()->countOf('widget', new ChangeId(self::PULL), new CommitId(self::HEAD));
    }

    private function failedJobs(): GitHubFailedJobs
    {
        $clock = new MockClock('2026-11-25 10:00:00 UTC');
        $identity = new RecordedInstallation($clock, 'installation-secret')->client();
        $jwt = new AppJwt('12345', AppKey::generate()->private, $clock);
        $tokens = new InstallationTokens(new InstallationTokenMinter($jwt, $identity, new NullLogger()), '678', $clock);
        $expected = ExpectedInstallation::fromSettings('contents:write,pull_requests:write,workflows:write', 'acme/widget,acme/gadget');
        $readings = FreshReadings::at($clock);
        $readBack = new InstallationReadBack(new InstallationReader($jwt, $tokens, new GitHubCalls($identity, $readings, $tokens)), $expected, new NullLogger());
        $calls = new GitHubCalls(new MockHttpClient($this->answer(...), 'https://api.github.com'), $readings, $tokens);

        return new GitHubFailedJobs(new PartIssueCalls($calls, new CheckedInstallationTokens($readBack, $tokens), new NextLinks()), new WatchedRepositories(['widget' => ['github' => 'acme/widget']]), new GitHubMoments(), new GitHubCiRuns(new GitHubMoments(), $clock));
    }

    private function answer(string $method, string $url): ResponseInterface
    {
        $path = (string) parse_url($url, PHP_URL_PATH);
        $query = parse_url($url, PHP_URL_QUERY);
        $this->requests[] = $method.' '.$path.($this->withQueries && is_string($query) ? '?'.$query : '');
        $key = 1 === preg_match('#/actions/runs/(\d+)/jobs$#', $path, $run) ? 'jobs/'.$run[1] : (str_ends_with($path, '/check-suites') ? 'suites' : 'runs');
        $answer = $this->answers[$key] ?? ('suites' === $key ? $this->listing('check_suites', []) : throw new LogicException('No recorded answer for '.$url));

        return is_int($answer) ? new MockResponse('{"message":"Failed"}', ['http_code' => $answer]) : new MockResponse($answer, ['response_headers' => $this->headers]);
    }

    /**
     * @return array<string, mixed>
     */
    private function workflowRun(int $id, int $number, string $conclusion): array
    {
        return ['id' => $id, 'workflow_id' => 10, 'run_number' => $number, 'run_attempt' => 1, 'event' => 'pull_request', 'head_sha' => self::HEAD, 'status' => 'completed', 'conclusion' => $conclusion, 'created_at' => '2026-11-02T09:00:00Z', 'pull_requests' => [['number' => 7]]];
    }

    /**
     * @param list<array<mixed>> $entries
     */
    private function listing(string $key, array $entries): string
    {
        return json_encode(['total_count' => count($entries), $key => $entries], JSON_THROW_ON_ERROR);
    }
}
