<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubForge;

use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\MainCheckDuration;
use Intakt\Plugin\Forge\Contract\MainCiRun;
use Intakt\Plugin\GitHubForge\Domain\ExpectedInstallation;
use Intakt\Plugin\GitHubForge\Infrastructure\AppJwt;
use Intakt\Plugin\GitHubForge\Infrastructure\CheckedInstallationTokens;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubCalls;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubCiJobs;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubMainCheckDurations;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubMoments;
use Intakt\Plugin\GitHubForge\Infrastructure\InstallationReadBack;
use Intakt\Plugin\GitHubForge\Infrastructure\InstallationReader;
use Intakt\Plugin\GitHubForge\Infrastructure\InstallationTokenMinter;
use Intakt\Plugin\GitHubForge\Infrastructure\InstallationTokens;
use Intakt\Plugin\GitHubForge\Infrastructure\NextLinks;
use Intakt\Plugin\GitHubForge\Infrastructure\PartIssueCalls;
use Intakt\Plugin\GitHubForge\Infrastructure\RepositoryAddress;
use Intakt\Plugin\GitHubForge\Infrastructure\WatchedRepositories;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\ResponseInterface;

#[CoversClass(GitHubMainCheckDurations::class)]
#[CoversClass(GitHubCiJobs::class)]
#[UsesClass(MainCiRun::class)]
#[UsesClass(MainCheckDuration::class)]
#[UsesClass(GitHubMoments::class)]
#[UsesClass(PartIssueCalls::class)]
#[UsesClass(RepositoryAddress::class)]
#[UsesClass(WatchedRepositories::class)]
#[UsesClass(GitHubCalls::class)]
#[UsesClass(CheckedInstallationTokens::class)]
#[UsesClass(InstallationTokens::class)]
#[UsesClass(NextLinks::class)]
final class GitHubMainCheckDurationsTest extends TestCase
{
    private const string RUNS = 'https://api.github.com/repos/acme/widget/actions/workflows/ci.yml/runs?branch=main&status=completed&per_page=10';

    /** @var list<string> */
    private array $requests = [];

    /** @var array<string, string> */
    private array $answers = [];

    public function testTheCompletedRunsOfTheGateWorkflowOnTheBranchAreListedNewestFirst(): void
    {
        $this->answers[self::RUNS] = $this->runs([$this->listedRun(30, 2), $this->listedRun(29, 1)]);

        self::assertEquals([new MainCiRun(30, 2), new MainCiRun(29, 1)], $this->durations()->completedRunsOn('widget', 'main'));
        self::assertSame(['GET '.self::RUNS], $this->requests);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function runsThatAreNotMainsCheck(): iterable
    {
        yield 'a pull request run' => [['event' => 'pull_request']];
        yield 'another branch' => [['head_branch' => 'feature']];
        yield 'another workflow' => [['path' => '.github/workflows/journeys.yml']];
        yield 'a run still in progress' => [['status' => 'in_progress']];
    }

    /**
     * @param array<string, mixed> $override
     */
    #[DataProvider('runsThatAreNotMainsCheck')]
    public function testARunGitHubListedDespiteTheFilterIsLeftOut(array $override): void
    {
        $this->answers[self::RUNS] = $this->runs([$override + $this->listedRun(31, 1), $this->listedRun(30, 1)]);

        self::assertEquals([new MainCiRun(30, 1)], $this->durations()->completedRunsOn('widget', 'main'));
    }

    public function testTheNightlyAndManualRunsOfMainAreListed(): void
    {
        $this->answers[self::RUNS] = $this->runs([['event' => 'schedule'] + $this->listedRun(31, 1), ['event' => 'workflow_dispatch'] + $this->listedRun(30, 1)]);

        self::assertCount(2, $this->durations()->completedRunsOn('widget', 'main'));
    }

    public function testAProjectWithoutAGitHubRepositoryHasNoRunsAndCostsNoRead(): void
    {
        self::assertSame([[], []], [$this->durations()->completedRunsOn('local', 'main'), $this->requests]);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function listingsThatAreNoRead(): iterable
    {
        yield 'not JSON' => ['<html>'];
        yield 'a list' => ['[]'];
        yield 'no runs' => ['{"total_count":0}'];
        yield 'a run without an attempt' => ['{"workflow_runs":[{"id":30,"status":"completed","head_branch":"main","event":"push","path":".github/workflows/ci.yml"}]}'];
        yield 'a run without an id' => ['{"workflow_runs":[{"run_attempt":1,"status":"completed","head_branch":"main","event":"push","path":".github/workflows/ci.yml"}]}'];
        yield 'a run without a status' => ['{"workflow_runs":[{"id":30,"run_attempt":1,"head_branch":"main","event":"push","path":".github/workflows/ci.yml"}]}'];
        yield 'an error status' => ['502'];
    }

    #[DataProvider('listingsThatAreNoRead')]
    public function testAListingThatIsNotAListOfRunsFailsTheRead(string $answer): void
    {
        $this->answers[self::RUNS] = $answer;

        $this->expectException(ForgeReadFailed::class);

        $this->durations()->completedRunsOn('widget', 'main');
    }

    public function testTheCheckJobOfTheAttemptIsMeasuredFromItsStartToItsEnd(): void
    {
        $this->answers[$this->jobsOf(30, 2)] = $this->jobs([$this->ofAttempt(30, 2, self::jobOf('main', '2026-11-25T09:00:00Z', '2026-11-25T09:00:10Z')), $this->ofAttempt(30, 2, self::jobOf('check', '2026-11-25T09:00:05Z', '2026-11-25T09:24:35Z'))]);

        $check = $this->durations()->checkOf('widget', new MainCiRun(30, 2));

        self::assertSame([1470, '2026-11-25T09:24:35+00:00'], [$check?->seconds, $check?->completedAt->format(DATE_ATOM)]);
        self::assertSame(['GET '.$this->jobsOf(30, 2)], $this->requests);
    }

    public function testACheckJobThatTimedOutIsMeasuredToo(): void
    {
        $this->answers[$this->jobsOf(30, 1)] = $this->jobs([['conclusion' => 'cancelled'] + self::jobOf('check', '2026-11-25T09:00:00Z', '2026-11-25T09:30:00Z')]);

        self::assertSame(1800, $this->durations()->checkOf('widget', new MainCiRun(30, 1))?->seconds);
    }

    /**
     * @return iterable<string, array{list<array<string, mixed>>}>
     */
    public static function attemptsWithoutACheck(): iterable
    {
        yield 'a skipped check job' => [[['conclusion' => 'skipped'] + self::jobOf('check', '2026-11-25T09:00:00Z', '2026-11-25T09:00:00Z')]];
        yield 'no check job' => [[self::jobOf('main', '2026-11-25T09:00:00Z', '2026-11-25T09:01:00Z')]];
        yield 'a check job of a matrix' => [[self::jobOf('check (arm64)', '2026-11-25T09:00:00Z', '2026-11-25T09:20:00Z')]];
    }

    /**
     * @param list<array<string, mixed>> $jobs
     */
    #[DataProvider('attemptsWithoutACheck')]
    public function testAnAttemptThatRanNoCheckJobHasNoDuration(array $jobs): void
    {
        $this->answers[$this->jobsOf(30, 1)] = $this->jobs($jobs);

        self::assertNull($this->durations()->checkOf('widget', new MainCiRun(30, 1)));
    }

    /**
     * @return iterable<string, array{list<array<string, mixed>>}>
     */
    public static function jobListingsThatAreNoRead(): iterable
    {
        yield 'a job of another attempt' => [[['run_attempt' => 2] + self::jobOf('check', '2026-11-25T09:00:00Z', '2026-11-25T09:20:00Z')]];
        yield 'a job of another run' => [[['run_id' => 29] + self::jobOf('check', '2026-11-25T09:00:00Z', '2026-11-25T09:20:00Z')]];
        yield 'an unfinished check job' => [[['status' => 'in_progress'] + self::jobOf('check', '2026-11-25T09:00:00Z', '2026-11-25T09:20:00Z')]];
        yield 'an end before the start' => [[self::jobOf('check', '2026-11-25T09:20:00Z', '2026-11-25T09:00:00Z')]];
        yield 'an unreadable start' => [[self::jobOf('check', '2026-11-25 09:00:00', '2026-11-25T09:20:00Z')]];
        yield 'no end' => [[['completed_at' => null] + self::jobOf('check', '2026-11-25T09:00:00Z', '2026-11-25T09:20:00Z')]];
        yield 'two check jobs' => [[self::jobOf('check', '2026-11-25T09:00:00Z', '2026-11-25T09:20:00Z'), self::jobOf('check', '2026-11-25T09:00:00Z', '2026-11-25T09:21:00Z')]];
        yield 'a job without a name beside another job' => [[self::jobOf('main', '2026-11-25T09:00:00Z', '2026-11-25T09:01:00Z'), array_diff_key(self::jobOf('check', '2026-11-25T09:00:00Z', '2026-11-25T09:20:00Z'), ['name' => true])]];
        yield 'a job with an empty name' => [[['name' => ''] + self::jobOf('check', '2026-11-25T09:00:00Z', '2026-11-25T09:20:00Z')]];
        yield 'a job named by a number' => [[['name' => 7] + self::jobOf('check', '2026-11-25T09:00:00Z', '2026-11-25T09:20:00Z')]];
    }

    /**
     * @param list<array<string, mixed>> $jobs
     */
    #[DataProvider('jobListingsThatAreNoRead')]
    public function testAJobListingThatDoesNotMeasureThisAttemptFailsTheRead(array $jobs): void
    {
        $this->answers[$this->jobsOf(30, 1)] = $this->jobs($jobs);

        $this->expectException(ForgeReadFailed::class);

        $this->durations()->checkOf('widget', new MainCiRun(30, 1));
    }

    public function testAJobListingGitHubPagesFailsTheRead(): void
    {
        $this->answers[$this->jobsOf(30, 1)] = '{"total_count":120,"jobs":[]}';

        $this->expectExceptionObject(new ForgeReadFailed('GitHub listed more "jobs" than one page for one head.'));

        $this->durations()->checkOf('widget', new MainCiRun(30, 1));
    }

    /**
     * @return array<string, mixed>
     */
    private function listedRun(int $id, int $attempt): array
    {
        return ['id' => $id, 'run_attempt' => $attempt, 'status' => 'completed', 'conclusion' => 'success', 'head_branch' => 'main', 'event' => 'push', 'path' => '.github/workflows/ci.yml', 'pull_requests' => []];
    }

    /**
     * @param list<array<string, mixed>> $runs
     */
    private function runs(array $runs): string
    {
        return (string) json_encode(['total_count' => 250, 'workflow_runs' => $runs]);
    }

    private function durations(): GitHubMainCheckDurations
    {
        $clock = new MockClock('2026-11-25 10:00:00 UTC');
        $identity = new RecordedInstallation($clock, 'installation-secret')->client();
        $jwt = new AppJwt('12345', AppKey::generate()->private, $clock);
        $tokens = new InstallationTokens(new InstallationTokenMinter($jwt, $identity, new NullLogger()), '678', $clock);
        $expected = ExpectedInstallation::fromSettings('contents:write,pull_requests:write,workflows:write', 'acme/widget,acme/gadget');
        $readings = FreshReadings::at($clock);
        $readBack = new InstallationReadBack(new InstallationReader($jwt, $tokens, new GitHubCalls($identity, $readings, $tokens)), $expected, new NullLogger());
        $calls = new GitHubCalls(new MockHttpClient($this->answer(...), 'https://api.github.com'), $readings, $tokens);
        $partCalls = new PartIssueCalls($calls, new CheckedInstallationTokens($readBack, $tokens), new NextLinks());

        return new GitHubMainCheckDurations(new GitHubCiJobs($partCalls, new GitHubMoments()), new WatchedRepositories(['widget' => ['github' => 'acme/widget'], 'local' => []]), new GitHubMoments());
    }

    private function answer(string $method, string $url): ResponseInterface
    {
        $this->requests[] = $method.' '.$url;
        $answer = $this->answers[$url] ?? '404';

        return 1 === preg_match('/^\d{3}$/', $answer) ? new MockResponse('{"message":"Failed"}', ['http_code' => (int) $answer]) : new MockResponse($answer);
    }

    private function jobsOf(int $run, int $attempt): string
    {
        return sprintf('https://api.github.com/repos/acme/widget/actions/runs/%d/attempts/%d/jobs?per_page=100', $run, $attempt);
    }

    /**
     * @return array<string, mixed>
     */
    private static function jobOf(string $name, ?string $startedAt, ?string $completedAt): array
    {
        return ['run_id' => 30, 'run_attempt' => 1, 'name' => $name, 'status' => 'completed', 'conclusion' => 'success', 'started_at' => $startedAt, 'completed_at' => $completedAt, 'steps' => []];
    }

    /**
     * @param array<string, mixed> $job
     *
     * @return array<string, mixed>
     */
    private function ofAttempt(int $run, int $attempt, array $job): array
    {
        return ['run_id' => $run, 'run_attempt' => $attempt] + $job;
    }

    /**
     * @param list<array<string, mixed>> $jobs
     */
    private function jobs(array $jobs): string
    {
        return (string) json_encode(['total_count' => count($jobs), 'jobs' => $jobs]);
    }
}
